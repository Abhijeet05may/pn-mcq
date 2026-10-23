<?php

/**
 * One request to Claude, Gemini or OpenAI, for jobs that need JSON back
 * and may need two providers at once (the question generator writes
 * with one and reviews with another).
 *
 * Ai::send() stays as it is for the older helpers; this sits beside it
 * because it needs more: a retry, images, JSON mode, a cached prompt
 * prefix, and a result that reports failure instead of throwing, so a
 * batch can carry on past one bad call.
 *
 * Keys are the ones super/ai.php keeps for each provider (Ai::apiKey),
 * read on the server only. Nothing about students is ever passed in.
 */

declare(strict_types=1);

final class AiClient
{
    private const ANTHROPIC_VERSION = '2023-06-01';

    /**
     * @param string $system  instructions that do not change between calls
     * @param string $user    this call's request
     * @param array  $opts {
     *   max_tokens?: int     output allowance (default 4000)
     *   json?: bool          ask for a JSON object back
     *   schema?: array       JSON schema; used by Claude's structured output
     *   context?: string     a second, stable block after $system; with
     *                        Claude it is marked for prompt caching, so a
     *                        run's later calls pay a tenth for it
     *   images?: array       [['mime' => 'image/png', 'data' => bytes], ...]
     *   timeout?: int        seconds for the whole call (default 60)
     *   who?: string         ai_usage key, e.g. 'aigen:claude'
     * }
     * @return array{ok:bool,text:string,json:?array,input_tokens:int,output_tokens:int,error:?string,status:int,ms:int}
     */
    public static function call(string $provider, string $model, string $system, string $user, array $opts = []): array
    {
        $fail = static fn(string $msg, int $status = 0, int $ms = 0): array =>
            ['ok' => false, 'text' => '', 'json' => null, 'input_tokens' => 0, 'output_tokens' => 0, 'error' => $msg, 'status' => $status, 'ms' => $ms];

        if (!function_exists('curl_init')) {
            return $fail('This server cannot reach the AI provider (curl is missing).');
        }
        if (!isset(Ai::PROVIDERS[$provider])) {
            return $fail('Unknown AI provider "' . $provider . '".');
        }
        $key = Ai::apiKey($provider);
        if ($key === null || $key === '') {
            return $fail('There is no API key for ' . Ai::PROVIDERS[$provider]['label'] . '. Add it under Super admin → AI helpers.');
        }

        [$url, $headers, $body] = self::request($provider, $key, $model, $system, $user, $opts);
        $timeout = max(5, (int)($opts['timeout'] ?? 60));

        // One retry, and only for answers that mean "try again shortly".
        // A timeout is not retried: the step has a time budget, and a
        // second minute-long wait would blow it.
        $started = microtime(true);
        for ($try = 0; ; $try++) {
            [$raw, $code, $err, $retryAfter] = self::post($url, $headers, $body, $timeout);
            $retryable = $code === 429 || $code >= 500 || ($raw === false && !str_contains(strtolower($err), 'timed out'));
            if ($try === 0 && $retryable) {
                sleep(max(1, min(5, $retryAfter ?: 2)));
                continue;
            }
            break;
        }
        $ms = (int)round((microtime(true) - $started) * 1000);

        if ($raw === false || $code !== 200) {
            // The provider's own words go to the log; the key never does.
            error_log(sprintf('AI %s/%s failed (%d, %d ms): %s', $provider, $model, $code, $ms,
                $err !== '' ? $err : substr((string)$raw, 0, 400)));
            return $fail(match (true) {
                $raw === false && str_contains(strtolower($err), 'timed out') => 'The AI provider took too long to answer.',
                $raw === false                  => 'Could not reach the AI provider.',
                $code === 401 || $code === 403 => 'The AI provider refused the API key.',
                $code === 404                  => 'The AI provider does not know the model "' . $model . '".',
                $code === 400                  => 'The AI provider rejected the request (error 400). The model may not support this kind of request.',
                $code === 429 || $code === 529 => 'The AI provider is busy or out of credit.',
                default                        => 'The AI provider failed (error ' . $code . ').',
            }, $code, $ms);
        }

        $data = json_decode((string)$raw, true) ?: [];
        [$text, $in, $out, $cutOff] = self::read($provider, $data);
        self::logUsage((string)($opts['who'] ?? ('ai:' . $provider)), $in, $out);

        if ($cutOff) {
            error_log(sprintf('AI %s/%s answer was cut off at the token limit (%d ms)', $provider, $model, $ms));
            return ['ok' => false, 'text' => $text, 'json' => null, 'input_tokens' => $in, 'output_tokens' => $out,
                    'error' => 'The AI answer was cut off before it finished.', 'status' => $code, 'ms' => $ms];
        }
        if (trim($text) === '') {
            return ['ok' => false, 'text' => '', 'json' => null, 'input_tokens' => $in, 'output_tokens' => $out,
                    'error' => 'The AI provider sent an empty answer.', 'status' => $code, 'ms' => $ms];
        }

        $json = null;
        if (!empty($opts['json'])) {
            $json = self::parseJson($text);
            if ($json === null) {
                return ['ok' => false, 'text' => $text, 'json' => null, 'input_tokens' => $in, 'output_tokens' => $out,
                        'error' => 'The AI answer was not valid JSON.', 'status' => $code, 'ms' => $ms];
            }
        }
        return ['ok' => true, 'text' => $text, 'json' => $json, 'input_tokens' => $in, 'output_tokens' => $out,
                'error' => null, 'status' => $code, 'ms' => $ms];
    }

    /** @return array{0:string,1:string[],2:string} url, headers, JSON body */
    private static function request(string $provider, string $key, string $model, string $system, string $user, array $opts): array
    {
        $max     = max(256, (int)($opts['max_tokens'] ?? 4000));
        $context = (string)($opts['context'] ?? '');
        $images  = (array)($opts['images'] ?? []);
        $json    = !empty($opts['json']);

        switch ($provider) {
            case 'gemini':
                $parts = [];
                foreach ($images as $img) {
                    $parts[] = ['inline_data' => ['mime_type' => (string)$img['mime'], 'data' => base64_encode((string)$img['data'])]];
                }
                $parts[] = ['text' => $user];
                // Gemini's newer models think inside the same allowance,
                // so it is doubled or the JSON comes back cut short.
                $gen = ['maxOutputTokens' => $max * 2];
                if ($json) {
                    $gen['responseMimeType'] = 'application/json';
                }
                $body = [
                    'systemInstruction' => ['parts' => [['text' => trim($system . "\n\n" . $context)]]],
                    'contents'          => [['role' => 'user', 'parts' => $parts]],
                    'generationConfig'  => $gen,
                ];
                return [
                    AI_API_URL ?? 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
                    ['x-goog-api-key: ' . $key],
                    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                ];

            case 'openai':
                $content = [['type' => 'text', 'text' => $user]];
                foreach ($images as $img) {
                    $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $img['mime'] . ';base64,' . base64_encode((string)$img['data'])]];
                }
                $body = [
                    'model' => $model,
                    'max_completion_tokens' => $max * 2,
                    'messages' => [
                        ['role' => 'system', 'content' => trim($system . "\n\n" . $context)],
                        ['role' => 'user', 'content' => $content],
                    ],
                ];
                if ($json) {
                    $body['response_format'] = ['type' => 'json_object'];
                }
                return [
                    AI_API_URL ?? 'https://api.openai.com/v1/chat/completions',
                    ['authorization: Bearer ' . $key],
                    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                ];

            default:
                // The stable part is marked for caching. Claude caches only
                // a long enough prefix (4096 tokens on Haiku 4.5); a shorter
                // one is simply sent in full, with no error.
                $systemBlocks = [['type' => 'text', 'text' => $system]];
                if ($context !== '') {
                    $systemBlocks[] = ['type' => 'text', 'text' => $context, 'cache_control' => ['type' => 'ephemeral']];
                } else {
                    $systemBlocks[0]['cache_control'] = ['type' => 'ephemeral'];
                }
                $content = [];
                foreach ($images as $img) {
                    $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => (string)$img['mime'], 'data' => base64_encode((string)$img['data'])]];
                }
                $content[] = ['type' => 'text', 'text' => $user];
                $body = [
                    'model'      => $model,
                    'max_tokens' => $max,
                    'system'     => $systemBlocks,
                    'messages'   => [['role' => 'user', 'content' => $content]],
                ];
                if ($json && !empty($opts['schema'])) {
                    $body['output_config'] = ['format' => ['type' => 'json_schema', 'schema' => $opts['schema']]];
                }
                return [
                    AI_API_URL ?? 'https://api.anthropic.com/v1/messages',
                    ['x-api-key: ' . $key, 'anthropic-version: ' . self::ANTHROPIC_VERSION],
                    json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                ];
        }
    }

    /** @return array{0:string|false,1:int,2:string,3:int} body, status, curl error, retry-after seconds */
    private static function post(string $url, array $headers, string $body, int $timeout): array
    {
        $retryAfter = 0;
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => array_merge(['content-type: application/json'], $headers),
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = (int)trim(substr($line, 12));
                }
                return strlen($line);
            },
        ]);
        $raw  = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err  = curl_error($c);
        curl_close($c);
        return [$raw, $code, $err, $retryAfter];
    }

    /** @return array{0:string,1:int,2:int,3:bool} text, tokens in, tokens out, cut off */
    private static function read(string $provider, array $data): array
    {
        $text = '';
        if ($provider === 'gemini') {
            foreach ((array)($data['candidates'][0]['content']['parts'] ?? []) as $part) {
                // Thought summaries, when a model sends them, are not the answer.
                if (empty($part['thought'])) {
                    $text .= (string)($part['text'] ?? '');
                }
            }
            return [$text, (int)($data['usageMetadata']['promptTokenCount'] ?? 0),
                (int)($data['usageMetadata']['candidatesTokenCount'] ?? 0) + (int)($data['usageMetadata']['thoughtsTokenCount'] ?? 0),
                ($data['candidates'][0]['finishReason'] ?? '') === 'MAX_TOKENS'];
        }
        if ($provider === 'openai') {
            return [(string)($data['choices'][0]['message']['content'] ?? ''),
                (int)($data['usage']['prompt_tokens'] ?? 0), (int)($data['usage']['completion_tokens'] ?? 0),
                ($data['choices'][0]['finish_reason'] ?? '') === 'length'];
        }
        foreach ((array)($data['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= (string)$block['text'];
            }
        }
        // Cached input is billed apart from fresh input but is still input.
        $in = (int)($data['usage']['input_tokens'] ?? 0)
            + (int)($data['usage']['cache_creation_input_tokens'] ?? 0)
            + (int)($data['usage']['cache_read_input_tokens'] ?? 0);
        return [$text, $in, (int)($data['usage']['output_tokens'] ?? 0), ($data['stop_reason'] ?? '') === 'max_tokens'];
    }

    /** A JSON object from a reply, tolerating a ```json fence or a sentence around it. */
    public static function parseJson(string $text): ?array
    {
        $t = trim($text);
        $t = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $t);
        $j = json_decode($t, true);
        if (!is_array($j)) {
            $a = strpos($t, '{');
            $b = strrpos($t, '}');
            if ($a !== false && $b !== false && $b > $a) {
                $j = json_decode(substr($t, $a, $b - $a + 1), true);
            }
        }
        return is_array($j) ? $j : null;
    }

    private static function logUsage(string $who, int $in, int $out): void
    {
        Db::run(
            'INSERT INTO ai_usage (who, day, calls, input_tokens, output_tokens) VALUES (?, CURDATE(), 1, ?, ?)
             ON DUPLICATE KEY UPDATE calls = calls + 1,
                 input_tokens = input_tokens + VALUES(input_tokens),
                 output_tokens = output_tokens + VALUES(output_tokens)',
            [mb_substr($who, 0, 40), $in, $out]
        );
    }

    /** Count work against a daily limit kept in ai_usage (calls = items). */
    public static function countItems(string $who, int $n): void
    {
        if ($n <= 0) return;
        Db::run(
            'INSERT INTO ai_usage (who, day, calls) VALUES (?, CURDATE(), ?)
             ON DUPLICATE KEY UPDATE calls = calls + VALUES(calls)',
            [$who, $n]
        );
    }

    public static function itemsToday(string $who): int
    {
        return (int)Db::value('SELECT calls FROM ai_usage WHERE who = ? AND day = CURDATE()', [$who]);
    }
}
