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
     *   timeout?: int        seconds for each model tried (default 60)
     *   switch_on_timeout?: bool  on a timeout, try the next backup model
     *   who?: string         ai_usage key, e.g. 'aigen:claude'
     * }
     * @return array{ok:bool,text:string,json:?array,input_tokens:int,output_tokens:int,error:?string,status:int,ms:int,model:string}
     *         model is the one that actually answered (or was tried last)
     */
    public static function call(string $provider, string $model, string $system, string $user, array $opts = []): array
    {
        $fail = static fn(string $msg, int $status = 0, int $ms = 0): array =>
            ['ok' => false, 'text' => '', 'json' => null, 'input_tokens' => 0, 'output_tokens' => 0, 'error' => $msg, 'status' => $status, 'ms' => $ms, 'model' => $model];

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

        // The chosen model first, then the backups, skipping any still
        // resting after hitting its limit. A model that hits its limit
        // mid-run is rested and the next one answers the same request,
        // so a run carries on instead of stopping.
        $chain = self::usableChain($provider, $model);
        if (!$chain) {
            return $fail('Every ' . Ai::PROVIDERS[$provider]['label'] . ' model on the list has hit its limit. The first is free again at '
                . date('H:i', self::nextFree($provider, $model)) . '. Add more backup models under AI helpers, or wait.', 429);
        }
        $result = null;
        foreach ($chain as $i => $m) {
            $result = self::callModel($provider, $key, $m, $system, $user, $opts, $i < count($chain) - 1);
            if (empty($result['switch'])) {
                break;
            }
            // One move on a timeout, so a slow spell costs two waits at most.
            if ($result['status'] === 0) {
                $opts['switch_on_timeout'] = false;
            }
            self::pause($provider, $m, $result['pause']);
            error_log(sprintf('AI %s/%s %s; resting it until %s and trying the next model.',
                $provider, $m, $result['status'] === 0 ? 'was too slow' : 'hit its limit or is unavailable (' . $result['status'] . ')',
                date('Y-m-d H:i', time() + $result['pause'])));
        }
        unset($result['switch'], $result['pause']);
        return $result;
    }

    /**
     * One model, with one retry for "try again shortly".
     *
     * When a backup is waiting, a limit (429), an unknown model (404) or
     * an overloaded service (503, 529) is not retried here: the answer
     * comes back marked 'switch', with how long to rest this model.
     */
    private static function callModel(string $provider, string $key, string $model, string $system, string $user, array $opts, bool $hasBackup): array
    {
        $fail = static fn(string $msg, int $status = 0, int $ms = 0): array =>
            ['ok' => false, 'text' => '', 'json' => null, 'input_tokens' => 0, 'output_tokens' => 0, 'error' => $msg, 'status' => $status, 'ms' => $ms, 'model' => $model];

        [$url, $headers, $body] = self::request($provider, $key, $model, $system, $user, $opts);
        $timeout = max(5, (int)($opts['timeout'] ?? 60));

        // One retry, and only for answers that mean "try again shortly".
        // A timeout is not retried: the step has a time budget, and a
        // second minute-long wait would blow it.
        $started = microtime(true);
        for ($try = 0; ; $try++) {
            [$raw, $code, $err, $retryAfter] = self::post($url, $headers, $body, $timeout);
            if ($hasBackup && in_array($code, [404, 429, 503, 529], true)) {
                return $fail('switch', $code, (int)round((microtime(true) - $started) * 1000))
                    + ['switch' => true, 'pause' => self::restFor($code, (string)$raw, $retryAfter)];
            }
            $retryable = $code === 429 || $code >= 500 || ($raw === false && !str_contains(strtolower($err), 'timed out'));
            if ($try === 0 && $retryable) {
                sleep(max(1, min(5, $retryAfter ?: 2)));
                continue;
            }
            break;
        }
        $ms = (int)round((microtime(true) - $started) * 1000);
        // A model that sent nothing before the timeout is usually Google
        // being slow for a spell. Callers that ask for it (the AI fixer) go
        // to the next model instead of failing, and the slow one rests.
        if ($hasBackup && !empty($opts['switch_on_timeout']) && $raw === false && str_contains(strtolower($err), 'timed out')) {
            return $fail('switch', 0, $ms) + ['switch' => true, 'pause' => self::SLOW_REST];
        }
        if ($code === 429 || $code === 404) {
            // The last model on the list: rested too, so the next request
            // does not waste a call on it.
            self::pause($provider, $model, self::restFor($code, (string)$raw, $retryAfter));
        }

        if ($raw === false || $code !== 200) {
            // The provider's own words go to the log; the key never does.
            error_log(sprintf('AI %s/%s failed (%d, %d ms): %s', $provider, $model, $code, $ms,
                $err !== '' ? $err : substr((string)$raw, 0, 400)));
            $timedOut = $raw === false && str_contains(strtolower($err), 'timed out');
            return ['timeout' => $timedOut] + $fail(match (true) {
                $timedOut                       => 'The AI provider took too long to answer.',
                $raw === false                  => 'Could not reach the AI provider.',
                // Gemini answers a bad key with 400, not 401.
                $code === 401 || $code === 403 || ($code === 400 && str_contains((string)$raw, 'API_KEY_INVALID'))
                                               => 'The AI provider refused the API key. Check it, or paste it again, under Super admin → AI helpers.',
                $code === 404                  => 'The AI provider does not know the model "' . $model . '".',
                $code === 400                  => 'The AI provider rejected the request (error 400). The model may not support this kind of request.',
                $code === 429                  => 'The AI model "' . $model . '" has hit its limit (on a free plan only so many requests are allowed a minute and a day). Add backup models under AI helpers, or wait.',
                $code === 529                  => 'The AI provider is busy.',
                default                        => 'The AI provider failed (error ' . $code . ').',
            }, $code, $ms);
        }

        $data = json_decode((string)$raw, true) ?: [];
        [$text, $in, $out, $cutOff] = self::read($provider, $data);
        self::logUsage((string)($opts['who'] ?? ('ai:' . $provider)), $in, $out);

        if ($cutOff) {
            error_log(sprintf('AI %s/%s answer was cut off at the token limit (%d ms)', $provider, $model, $ms));
            return ['ok' => false, 'text' => $text, 'json' => null, 'input_tokens' => $in, 'output_tokens' => $out,
                    'error' => 'The AI answer was cut off before it finished.', 'status' => $code, 'ms' => $ms, 'model' => $model];
        }
        if (trim($text) === '') {
            return ['ok' => false, 'text' => '', 'json' => null, 'input_tokens' => $in, 'output_tokens' => $out,
                    'error' => 'The AI provider sent an empty answer.', 'status' => $code, 'ms' => $ms, 'model' => $model];
        }

        $json = null;
        if (!empty($opts['json'])) {
            $json = self::parseJson($text);
            if ($json === null) {
                // Question text only, never a key: enough to see what went wrong.
                error_log(sprintf('AI %s/%s answer was not valid JSON (%s): %s', $provider, $model, json_last_error_msg(),
                    mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 300)));
                return ['ok' => false, 'text' => $text, 'json' => null, 'input_tokens' => $in, 'output_tokens' => $out,
                        'error' => 'The AI answer was not valid JSON.', 'status' => $code, 'ms' => $ms, 'model' => $model];
            }
        }
        return ['ok' => true, 'text' => $text, 'json' => $json, 'input_tokens' => $in, 'output_tokens' => $out,
                'error' => null, 'status' => $code, 'ms' => $ms, 'model' => $model];
    }

    // ---- backup models ------------------------------------------------------

    /**
     * Backups tried, in order, when a model hits its limit. Gemini's
     * default is its free-tier text models, newest first; the others have
     * none until the super admin adds some.
     */
    /** Seconds a model rests after timing out on a caller with switch_on_timeout. */
    public const SLOW_REST = 600;

    public const DEFAULT_BACKUPS = [
        'gemini' => ['gemini-3.8-flash', 'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-flash-lite'],
        'claude' => [],
        'openai' => [],
    ];

    /** @return string[] the backup list for a provider, as saved or the default */
    public static function backups(string $provider): array
    {
        $saved = get_setting('ai_backups_' . $provider);
        if ($saved === null) {
            return self::DEFAULT_BACKUPS[$provider] ?? [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $saved)),
            static fn($m) => preg_match('#^[A-Za-z0-9.\-:_/]{2,60}$#', $m) === 1));
    }

    /** The chosen model, then its backups; each once. */
    public static function chain(string $provider, string $model): array
    {
        return array_values(array_unique(array_merge([$model], self::backups($provider))));
    }

    /** The chain without the models that are still resting. */
    public static function usableChain(string $provider, string $model): array
    {
        $paused = self::paused();
        return array_values(array_filter(self::chain($provider, $model), static fn($m) => ($paused["$provider|$m"] ?? 0) <= time()));
    }

    /** provider|model => unix time it may be used again; expired ones dropped. */
    public static function paused(): array
    {
        $j = json_decode((string)(get_setting('ai_model_pauses') ?? ''), true);
        return is_array($j) ? array_filter(array_map('intval', $j), static fn($t) => $t > time()) : [];
    }

    public static function pause(string $provider, string $model, int $seconds): void
    {
        $p = self::paused();
        $p["$provider|$model"] = time() + max(10, $seconds);
        set_setting('ai_model_pauses', json_encode($p));
        settings_cache(true);
    }

    public static function clearPauses(): void
    {
        set_setting('ai_model_pauses', '');
        settings_cache(true);
    }

    public static function nextFree(string $provider, string $model): int
    {
        $p = self::paused();
        $times = array_filter(array_map(static fn($m) => $p["$provider|$m"] ?? 0, self::chain($provider, $model)));
        return $times ? min($times) : time();
    }

    /**
     * How long to rest a model. A daily quota (Gemini's free tier counts
     * requests per day, reset at midnight Pacific time) rests it until
     * then; a per-minute one for the delay the provider asks for; an
     * unknown model for six hours; an overloaded service for a minute.
     */
    public static function restFor(int $code, string $body, int $retryAfter): int
    {
        if ($code === 404) {
            return 6 * 3600;
        }
        if ($code === 429 && preg_match('/per ?day|PerDay|daily/i', $body)) {
            $pt = new DateTimeZone('America/Los_Angeles');
            $midnight = (new DateTimeImmutable('tomorrow', $pt))->getTimestamp();
            return max(60, $midnight - time() + 60);
        }
        if ($code === 429 && preg_match('/"retryDelay"\s*:\s*"(\d+)(?:\.\d+)?s"/', $body, $m)) {
            return (int)$m[1] + 2;
        }
        return max(60, $retryAfter);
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
                    // A test stand-in gets the model as a query, since Gemini names it in the path.
                    AI_API_URL !== null ? AI_API_URL . '?model=' . rawurlencode($model)
                        : 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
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
        $t = self::latexSafeJson($t);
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

    /** LaTeX commands that begin with a letter JSON reads as an escape (\b \f \n \r \t). */
    private const LATEX_EXACT  = ['bar', 'beta', 'bf', 'bot', 'ne', 'neq', 'ni', 'not', 'nu', 'rho', 'rm', 'tan', 'tanh', 'tau', 'to', 'top'];
    private const LATEX_PREFIX = ['backslash', 'begin', 'big', 'Big', 'binom', 'bmod', 'bold', 'bullet', 'frac', 'forall', 'nabla', 'newline',
                                  'rangle', 'rceil', 'rfloor', 'right', 'tfrac', 'text', 'theta', 'tilde', 'times', 'triangle'];

    /**
     * Models often write LaTeX into JSON with single backslashes. "\alpha"
     * then makes the whole answer unreadable, and "\frac" or "\theta" is
     * silently read as a form feed or a tab. Inside strings, a backslash
     * that does not start a real escape, or that starts a LaTeX command,
     * is doubled; raw line breaks are escaped. Well-formed JSON passes
     * through unchanged, since "\\frac" is already a pair.
     */
    public static function latexSafeJson(string $t): string
    {
        $out = '';
        $in = false;
        $n = strlen($t);
        for ($i = 0; $i < $n; $i++) {
            $c = $t[$i];
            if (!$in) {
                $in = $c === '"';
                $out .= $c;
                continue;
            }
            if ($c === '"') {
                $in = false;
                $out .= $c;
            } elseif ($c === "\n" || $c === "\r" || $c === "\t") {
                $out .= ["\n" => '\n', "\r" => '\r', "\t" => '\t'][$c];
            } elseif ($c !== '\\') {
                $out .= $c;
            } else {
                $next = $t[$i + 1] ?? '';
                if ($next === '"' || $next === '\\' || $next === '/'
                    || ($next === 'u' && preg_match('/\G[0-9a-fA-F]{4}/', $t, $m, 0, $i + 2))) {
                    $out .= $c . $next;
                    $i++;
                } elseif (strpos('bfnrt', $next) !== false && $next !== '' && !self::isLatexCommand($t, $i + 1)) {
                    $out .= $c . $next;
                    $i++;
                } else {
                    $out .= '\\\\';
                }
            }
        }
        return $out;
    }

    private static function isLatexCommand(string $t, int $at): bool
    {
        preg_match('/\G[A-Za-z]+/', $t, $m, 0, $at);
        $word = $m[0] ?? '';
        if (in_array($word, self::LATEX_EXACT, true)) {
            return true;
        }
        foreach (self::LATEX_PREFIX as $p) {
            if (str_starts_with($word, $p)) {
                return true;
            }
        }
        return false;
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
