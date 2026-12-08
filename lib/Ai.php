<?php

/**
 * The AI helpers: explanations, doubt replies, study plans, practice
 * questions for students; solution drafts, question checks and
 * summaries for staff. All of it goes through the Claude Messages API
 * from the server with PHP's curl; the browser never sees the key.
 *
 * Off unless there is a key in the credentials file AND the super
 * admin has switched it on. Rules kept everywhere here:
 *   - never during a test: every student helper needs a closed paper
 *     the question was in (callers check), and nothing here is reachable
 *     from quiz.php;
 *   - no names, phone numbers or emails are sent, only questions and
 *     numbers;
 *   - answers worth keeping are cached in ai_cache, so the second
 *     student asking the same thing costs nothing;
 *   - each student has a daily limit of calls (cached answers are free).
 */

declare(strict_types=1);

final class Ai
{
    private const ANTHROPIC_VERSION = '2023-06-01';

    /** The provider's reply to the last failed send(), for AiClient::restFor(). */
    private static string $lastErrorBody = '';

    /** Tokens and model of the last call() that answered, for cached(). */
    private static ?array $lastCall = null;

    /**
     * Students who say a saved explanation looks wrong: at this many it is
     * deleted and the next student who asks gets a new one. A student may
     * say so FLAGS_PER_DAY times a day, once per saved explanation.
     */
    public const FLAG_DROP = 2;
    public const FLAGS_PER_DAY = 10;

    /**
     * The providers the helpers can talk to, with suggested models.
     * Model names change often; any name can be typed in super/ai.php,
     * these only fill the list and the defaults.
     */
    public const PROVIDERS = [
        'claude' => [
            'label'  => 'Claude (Anthropic)',
            'fast'   => 'claude-haiku-5-5',
            'smart'  => 'claude-sonnet-5-5',
            'models' => ['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'],
            'keys'   => 'console.anthropic.com → API keys',
        ],
        'openai' => [
            'label'  => 'ChatGPT (OpenAI)',
            'fast'   => 'gpt-5-mini',
            'smart'  => 'gpt-5',
            'models' => ['gpt-5-mini', 'gpt-5', 'gpt-4.1-mini', 'gpt-4.1', 'gpt-4o-mini', 'gpt-4o'],
            'keys'   => 'platform.openai.com → API keys',
        ],
        'gemini' => [
            'label'  => 'Gemini (Google)',
            'fast'   => 'gemini-2.5-flash',
            'smart'  => 'gemini-2.5-pro',
            'models' => ['gemini-2.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-pro'],
            'keys'   => 'aistudio.google.com → Get API key',
        ],
    ];

    public static function provider(): string
    {
        $p = (string)(get_setting('ai_provider') ?? 'claude');
        return isset(self::PROVIDERS[$p]) ? $p : 'claude';
    }

    /** The model for a provider and job, saved or suggested. */
    public static function model(string $provider, bool $smart): string
    {
        $which = $smart ? 'smart' : 'fast';
        $saved = get_setting("ai_model_{$which}_{$provider}");
        // Settings from before there was a choice of provider were Claude's.
        if (($saved === null || $saved === '') && $provider === 'claude') {
            $saved = get_setting("ai_model_{$which}");
        }
        return ($saved !== null && $saved !== '') ? (string)$saved : self::PROVIDERS[$provider][$which];
    }

    /** Where the key for a provider comes from: 'file', 'settings' or null. */
    public static function keySource(string $provider): ?string
    {
        if (AI_API_KEY !== null && AI_API_PROVIDER === $provider) {
            return 'file';
        }
        return get_setting('ai_key_' . $provider) ? 'settings' : null;
    }

    public static function apiKey(string $provider): ?string
    {
        if (AI_API_KEY !== null && AI_API_PROVIDER === $provider) {
            return AI_API_KEY;
        }
        $stored = get_setting('ai_key_' . $provider);
        return $stored ? self::decrypt($stored) : null;
    }

    /** "…a1b2", so the super admin can tell which key is saved without seeing it. */
    public static function keyHint(string $provider): ?string
    {
        $k = self::apiKey($provider);
        return $k === null ? null : '…' . substr($k, -4);
    }

    // A key saved from the page is kept encrypted (lib/Secret.php).
    public static function encrypt(string $plain): string
    {
        return Secret::encrypt($plain);
    }

    private static function decrypt(string $stored): ?string
    {
        return Secret::decrypt($stored);
    }

    public static function configured(): bool
    {
        return self::apiKey(self::provider()) !== null;
    }

    public static function enabled(): bool
    {
        return self::configured() && get_setting('ai_enabled') === '1';
    }

    public static function dailyLimit(): int
    {
        return max(0, (int)(get_setting('ai_daily_limit') ?? 20));
    }

    /** Is the AI teacher on for this student (the site's switch, and their account or plan)? */
    public static function forStudent(?int $studentId): bool
    {
        return $studentId !== null && self::enabled() && Access::allows('ai_per_day', ['id' => $studentId]);
    }

    /**
     * Calls a student has left today. Cached answers do not count. The
     * number a day is the student's own (Access, feature ai_per_day, set by
     * the admin per account type or plan), never more than the site's cap.
     */
    public static function remaining(int $studentId): int
    {
        $used = (int)Db::value('SELECT calls FROM ai_usage WHERE who = ? AND day = CURDATE()', ['student:' . $studentId]);
        $mine = Access::value('ai_per_day', ['id' => $studentId]);
        $limit = $mine === null ? self::dailyLimit() : min($mine, self::dailyLimit());
        return max(0, $limit - $used);
    }

    /**
     * What each student used, for super/ai_students.php: answers and tokens
     * over the last $days days (0: today), as the providers reported them
     * into ai_usage. Accounts only; a guest has no AI helpers.
     *
     * @return list<array{id:int,name:string,roll_no:string,type:string,days:int,answers:int,tin:int,tout:int}>
     */
    public static function usageByStudent(int $days, string $q = '', string $sort = 'answers', int $limit = 200): array
    {
        $args = [];
        $where = "u.who LIKE 'student:%' AND u.day >= CURDATE() - INTERVAL " . max(0, min($days, 400)) . ' DAY';
        $q = trim($q);
        if ($q !== '') {
            $where .= ' AND (s.name LIKE ? OR s.roll_no LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($args, $like, $like);
        }
        $order = safe_sort($sort, ['answers', 'tokens'], 'answers') === 'tokens' ? 'tokens DESC, answers DESC' : 'answers DESC, tokens DESC';
        $rows = Db::all("SELECT s.id, s.name, s.roll_no, s.account_type, s.signup_source,
                                COUNT(DISTINCT u.day) AS days, SUM(u.calls) AS answers,
                                SUM(u.input_tokens) AS tin, SUM(u.output_tokens) AS tout,
                                SUM(u.input_tokens) + SUM(u.output_tokens) AS tokens
                           FROM ai_usage u JOIN students s ON s.id = CAST(SUBSTRING(u.who, 9) AS UNSIGNED)
                          WHERE $where
                          GROUP BY s.id ORDER BY $order, s.name LIMIT " . max(1, $limit), $args);
        return array_map(static fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'roll_no' => (string)$r['roll_no'],
            'type' => Student::type($r), 'days' => (int)$r['days'], 'answers' => (int)$r['answers'],
            'tin' => (int)$r['tin'], 'tout' => (int)$r['tout']], $rows);
    }

    public const LANGUAGE_NAMES = ['hinglish' => 'Hinglish', 'english' => 'English', 'hindi' => 'Hindi'];

    /** The institute's language for AI answers (the super admin's setting). */
    public static function siteLanguage(): string
    {
        $l = (string)(get_setting('ai_language') ?? 'hinglish');
        return isset(self::LANGUAGE_NAMES[$l]) ? $l : 'hinglish';
    }

    /**
     * What a student may choose: Hinglish and English always, Hindi only
     * while the institute itself answers in Hindi.
     *
     * @return array<string,string>
     */
    public static function studentLanguages(): array
    {
        $out = ['hinglish' => 'Hinglish', 'english' => 'English'];
        if (self::siteLanguage() === 'hindi') {
            $out['hindi'] = 'Hindi';
        }
        return $out;
    }

    /** A student's own choice, or null for the institute's language. */
    public static function studentLanguage(int $studentId): ?string
    {
        try {
            $l = Db::value('SELECT ai_language FROM students WHERE id = ?', [$studentId]);
        } catch (PDOException) {
            return null; // a database before migration 016: the institute's language
        }
        return is_string($l) && isset(self::studentLanguages()[$l]) ? $l : null;
    }

    public static function setStudentLanguage(int $studentId, ?string $lang): void
    {
        $lang = $lang !== null && isset(self::studentLanguages()[$lang]) ? $lang : null;
        Db::update('students', ['ai_language' => $lang], 'id = ?', [$studentId]);
    }

    /**
     * The instruction for the reply's language. A student helper passes
     * the student, whose own choice comes first; staff tools pass nobody
     * and get the institute's language. Decided here and nowhere else.
     * The result is part of every cache key, so answers in different
     * languages are kept apart.
     */
    private static function language(?int $studentId = null): string
    {
        return match (self::languageCode($studentId)) {
            'english' => 'Reply in simple English.',
            'hindi'   => 'Reply in simple Hindi written in Devanagari, keeping technical terms and symbols in English.',
            default   => 'Reply in simple Hinglish (Hindi in Roman script mixed with English), the way a friendly Indian teacher talks to a student. Keep technical terms in English.',
        };
    }

    /** The language a reply is written in, as a key of LANGUAGE_NAMES. */
    private static function languageCode(?int $studentId = null): string
    {
        return ($studentId !== null ? self::studentLanguage($studentId) : null) ?? self::siteLanguage();
    }

    private static function system(string $role, ?int $studentId = null): string
    {
        return $role . ' ' . self::language($studentId)
            . ' Write maths with LaTeX between single dollar signs, like $v = u + at$. Keep it short and clear. Use plain text and simple numbered steps; no markdown headings, no tables.';
    }

    /**
     * The subject and the exams a question or chapter belongs to, for the
     * role line of a prompt: ['Physics', 'JEE Mains, NEET and BITSAT'].
     * Either is '' when it cannot be known. Every prompt names the
     * question's own subject and course, so a copy for an SSC institute is
     * never told it teaches physics for JEE.
     *
     * @return array{0:string,1:string}
     */
    public static function context(array $q): array
    {
        $subject = trim((string)($q['subject'] ?? ''));
        $course = trim((string)($q['category'] ?? ''));
        $chapterId = (int)($q['chapter_id'] ?? 0);
        if ($chapterId > 0 && ($subject === '' || $course === '')) {
            $row = Db::one('SELECT s.name AS subject, c.category FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id WHERE c.id = ?', [$chapterId]);
            $subject = $subject !== '' ? $subject : (string)($row['subject'] ?? '');
            $course = $course !== '' ? $course : (string)($row['category'] ?? '');
        }
        return [$subject !== '' ? $subject : self::onlySubject(), $course !== '' ? self::exams($course) : ''];
    }

    /** The subject when the site teaches only one, else ''. */
    public static function onlySubject(): string
    {
        $all = Subject::options();
        return count($all) === 1 ? (string)reset($all) : '';
    }

    /** "JEE Mains, NEET and BITSAT": a course and every course that offers its chapters to its students. */
    public static function exams(string $course): string
    {
        $names = array_values(array_unique(array_merge([$course], ExamBank::sharedWith($course))));
        return SiteProfile::listWords(array_map([Course::class, 'label'], $names));
    }

    /** The subjects of a paper's questions and the course it was sat for. @return array{0:string,1:string} */
    private static function attemptContext(array $attempt): array
    {
        $subjects = array_column(Db::all(
            'SELECT DISTINCT s.name FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id
               JOIN chapters c ON c.id = q.chapter_id JOIN subjects s ON s.id = c.subject_id
              WHERE aq.attempt_id = ? ORDER BY s.name', [(int)($attempt['id'] ?? 0)]), 'name');
        $course = (string)($attempt['category'] ?? '');
        return [SiteProfile::listWords($subjects) ?: self::onlySubject(), $course !== '' ? Course::label($course) : ''];
    }

    /** The subjects a student has answered and the course of their latest paper. @return array{0:string,1:string} */
    private static function studentContext(int $studentId): array
    {
        $subjects = array_column(Db::all(
            "SELECT DISTINCT s.name FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id
               JOIN questions q ON q.id = aa.question_id JOIN chapters c ON c.id = q.chapter_id JOIN subjects s ON s.id = c.subject_id
              WHERE a.student_id = ? AND a.status <> 'in_progress' ORDER BY s.name LIMIT 4", [$studentId]), 'name');
        $course = (string)Db::value("SELECT category FROM quiz_attempts WHERE student_id = ? AND category IS NOT NULL AND category <> ''
                                      ORDER BY id DESC LIMIT 1", [$studentId]);
        return [SiteProfile::listWords($subjects) ?: self::onlySubject(), $course !== '' ? Course::label($course) : ''];
    }

    /**
     * Puts a subject and exams into a prompt's role line. "{subject} " and
     * the clauses " for {exam}" and " preparing for {exam}" drop out when
     * the value is not known, so the sentence still reads.
     */
    public static function fill(string $prompt, string $subject, string $exam): string
    {
        return strtr($prompt, [
            '{subject} '            => $subject !== '' ? $subject . ' ' : '',
            ' preparing for {exam}' => $exam !== '' ? ' preparing for ' . $exam : '',
            ' for {exam}'           => $exam !== '' ? ' for ' . $exam : '',
            '{subject}'             => $subject !== '' ? $subject : 'the subject',
            '{exam}'                => $exam !== '' ? $exam : 'their exam',
        ]);
    }

    // ---- the call ----------------------------------------------------

    /**
     * One request to the API.
     *
     * @param string $who 'student:<id>' or 'staff:<id>', for usage and limits
     * @return string the reply text
     * @throws RuntimeException with a message safe to show
     */
    public static function call(string $who, string $system, string $prompt, bool $smart = false, int $maxTokens = 900): string
    {
        if (!self::enabled()) {
            throw new RuntimeException('The AI helper is switched off.');
        }
        if (str_starts_with($who, 'student:') && self::remaining((int)substr($who, 8)) <= 0) {
            throw new RuntimeException('You have used today\'s AI help. It resets tomorrow.');
        }
        $provider = self::provider();
        $model = self::model($provider, $smart);
        // The chosen model, then its backups (AiClient); one that has hit
        // its limit rests and the next answers, so the student still gets
        // an answer.
        $chain = AiClient::usableChain($provider, $model);
        if (!$chain) {
            throw new RuntimeException('The AI helper has reached today\'s limit. Please try again after ' . date('H:i', AiClient::nextFree($provider, $model)) . '.');
        }
        $r = null;
        foreach ($chain as $i => $m) {
            try {
                $r = self::send($provider, (string)self::apiKey($provider), $m, $system, $prompt, $maxTokens);
                // Kept for cached(): what the saved answer cost, so each reuse can say what it saved.
                self::$lastCall = ['in' => (int)$r['in'], 'out' => (int)$r['out'], 'model' => mb_substr((string)$m, 0, 60)];
                break;
            } catch (RuntimeException $e) {
                if (!in_array($e->getCode(), [404, 429, 503, 529], true)) {
                    throw $e;
                }
                AiClient::pause($provider, $m, AiClient::restFor($e->getCode(), self::$lastErrorBody, 0));
                if ($i === count($chain) - 1) {
                    throw $e;
                }
            }
        }

        Db::run(
            'INSERT INTO ai_usage (who, day, calls, input_tokens, output_tokens) VALUES (?, CURDATE(), 1, ?, ?)
             ON DUPLICATE KEY UPDATE calls = calls + 1,
                 input_tokens = input_tokens + VALUES(input_tokens),
                 output_tokens = output_tokens + VALUES(output_tokens)',
            [$who, $r['in'], $r['out']]
        );
        return $r['text'];
    }

    /**
     * The models this key may use, from the provider's own list. Asking
     * for the list is free, and a refused key fails here just as it
     * would on a real question, so this doubles as the key test.
     *
     * Only models that write text are kept: OpenAI's and Google's lists
     * also hold image, speech and embedding models that the helpers
     * cannot use.
     *
     * @return string[] model names, newest-looking first
     * @throws RuntimeException with a message safe to show
     */
    public static function listModels(string $provider, string $key): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The AI helper cannot run on this server (curl is missing).');
        }
        if ($key === '') {
            throw new RuntimeException('Paste the API key first.');
        }
        [$url, $headers] = match ($provider) {
            'openai' => ['https://api.openai.com/v1/models', ['authorization: Bearer ' . $key]],
            'gemini' => ['https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000', ['x-goog-api-key: ' . $key]],
            default  => ['https://api.anthropic.com/v1/models?limit=1000', ['x-api-key: ' . $key, 'anthropic-version: ' . self::ANTHROPIC_VERSION]],
        };
        $c = curl_init(AI_API_URL !== null ? AI_API_URL . '?list=models' : $url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $raw  = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err  = curl_error($c);
        curl_close($c);

        if ($raw === false || $code !== 200) {
            error_log("AI model list from $provider failed ($code): " . ($err ?: substr((string)$raw, 0, 500)));
            throw new RuntimeException(match (true) {
                $code === 401 || $code === 403 || $code === 400 => 'The provider refused this API key. Check that it is complete and belongs to ' . self::PROVIDERS[$provider]['label'] . '.',
                $code === 429 => 'The provider is limiting requests, or the account is out of credit. Try again in a minute.',
                $raw === false => 'Could not reach the provider from this server: ' . ($err ?: 'no answer') . '.',
                default => 'The provider did not send its model list (error ' . $code . '). Try again later.',
            });
        }

        $data = json_decode((string)$raw, true) ?: [];
        $out = [];
        if ($provider === 'gemini') {
            foreach ((array)($data['models'] ?? []) as $m) {
                $name = preg_replace('#^models/#', '', (string)($m['name'] ?? ''));
                if ($name !== '' && in_array('generateContent', (array)($m['supportedGenerationMethods'] ?? []), true)
                    && str_starts_with($name, 'gemini') && !preg_match('/embedding|image|tts|audio|live/i', $name)) {
                    $out[] = $name;
                }
            }
        } else {
            foreach ((array)($data['data'] ?? []) as $m) {
                $id = (string)($m['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                if ($provider === 'openai' && (!preg_match('/^(gpt-|o\d|chatgpt-)/', $id)
                    || preg_match('/audio|realtime|tts|transcribe|image|search|embedding|instruct/i', $id))) {
                    continue;
                }
                $out[] = $id;
            }
        }
        $out = array_values(array_unique($out));
        rsort($out, SORT_NATURAL);
        return $out;
    }

    /**
     * One request to one provider, in that provider's own format.
     *
     * Public so super/ai.php can test a key before saving it.
     *
     * @return array{text:string,in:int,out:int}
     * @throws RuntimeException with a message safe to show
     */
    public static function send(string $provider, string $key, string $model, string $system, string $prompt, int $maxTokens): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The AI helper cannot run on this server (curl is missing).');
        }
        if ($key === '') {
            throw new RuntimeException('There is no API key for this provider.');
        }

        // OpenAI's and Google's newer models spend part of the allowance
        // thinking before they write, so they are given more room or the
        // answer comes back cut off or empty.
        switch ($provider) {
            case 'openai':
                $url = 'https://api.openai.com/v1/chat/completions';
                $headers = ['authorization: Bearer ' . $key];
                $body = [
                    'model' => $model,
                    'max_completion_tokens' => $maxTokens * 4,
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $prompt]],
                ];
                break;
            case 'gemini':
                $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
                $headers = ['x-goog-api-key: ' . $key];
                $body = [
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                    'generationConfig' => ['maxOutputTokens' => $maxTokens * 4],
                ];
                break;
            default:
                $url = 'https://api.anthropic.com/v1/messages';
                $headers = ['x-api-key: ' . $key, 'anthropic-version: ' . self::ANTHROPIC_VERSION];
                $body = [
                    'model' => $model,
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                ];
        }

        // A test stand-in gets the model as a query, since Gemini names it in the path.
        $c = curl_init(AI_API_URL !== null ? AI_API_URL . '?model=' . rawurlencode($model) : $url);
        curl_setopt_array($c, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => array_merge(['content-type: application/json'], $headers),
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);
        $raw  = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $err  = curl_error($c);
        curl_close($c);

        $data = json_decode((string)$raw, true);
        if ($raw === false || $code !== 200) {
            // The provider's own message goes to the log, never to a student.
            error_log("AI call to $provider/$model failed ($code): " . ($err ?: substr((string)$raw, 0, 500)));
            // Kept for call(), to tell a daily limit from a per-minute one.
            self::$lastErrorBody = (string)$raw;
            throw new RuntimeException(match (true) {
                // Gemini answers a bad key with 400, not 401.
                $code === 401 || $code === 403 || ($code === 400 && str_contains((string)$raw, 'API_KEY_INVALID'))
                                               => 'The AI provider refused the API key. Check it under Super admin → AI helpers.',
                $code === 404                  => 'The AI provider does not know the model "' . $model . '". Check the model name.',
                $code === 429 || $code === 529 => 'The AI helper is busy or out of credit. Please try again later.',
                default                        => 'The AI helper could not answer just now. Please try again later.',
            }, $code);
        }

        $text = '';
        $in = $out = 0;
        if ($provider === 'openai') {
            $text = (string)($data['choices'][0]['message']['content'] ?? '');
            $in   = (int)($data['usage']['prompt_tokens'] ?? 0);
            $out  = (int)($data['usage']['completion_tokens'] ?? 0);
        } elseif ($provider === 'gemini') {
            foreach ((array)($data['candidates'][0]['content']['parts'] ?? []) as $part) {
                $text .= (string)($part['text'] ?? '');
            }
            $in  = (int)($data['usageMetadata']['promptTokenCount'] ?? 0);
            $out = (int)($data['usageMetadata']['candidatesTokenCount'] ?? 0);
        } else {
            foreach ((array)($data['content'] ?? []) as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $text .= $block['text'];
                }
            }
            $in  = (int)($data['usage']['input_tokens'] ?? 0);
            $out = (int)($data['usage']['output_tokens'] ?? 0);
        }
        $text = trim($text);
        if ($text === '') {
            throw new RuntimeException('The AI helper gave an empty answer. Please try again.');
        }
        return ['text' => $text, 'in' => $in, 'out' => $out];
    }

    /**
     * Return the cached answer, or make it with $make and keep it. A cached
     * answer given again is counted (hits, and a "saved:<kind>" line of
     * ai_usage with the tokens it would have cost), never against the
     * student's daily limit. $meta: 'given' and 'lang' of an explanation,
     * for the staff list.
     *
     * @param array{given?:string,lang?:string} $meta
     */
    private static function cached(string $kind, string $key, ?int $questionId, callable $make, array $meta = []): string
    {
        $hash = hash('sha256', $key);
        $ready = self::cacheReady();
        if ($ready) {
            $hit = Db::one('SELECT id, content, tokens_in, tokens_out FROM ai_cache WHERE kind = ? AND cache_key = ?', [$kind, $hash]);
            if ($hit) {
                self::noteReuse($kind, $hit);
                return (string)$hit['content'];
            }
        } else {
            $hit = Db::value('SELECT content FROM ai_cache WHERE kind = ? AND cache_key = ?', [$kind, $hash]);
            if ($hit !== null && $hit !== false) {
                return (string)$hit;
            }
        }
        self::$lastCall = null;
        $text = $make();
        $row = ['kind' => $kind, 'cache_key' => $hash, 'question_id' => $questionId, 'content' => $text, 'model' => self::$lastCall['model'] ?? null];
        if ($ready) {
            $row += ['tokens_in' => self::$lastCall['in'] ?? 0, 'tokens_out' => self::$lastCall['out'] ?? 0,
                'given' => isset($meta['given']) ? mb_substr($meta['given'], 0, 255) : null, 'lang' => $meta['lang'] ?? null];
        }
        Db::run(
            'INSERT INTO ai_cache (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')
             ON DUPLICATE KEY UPDATE content = VALUES(content)',
            array_values($row)
        );
        return $text;
    }

    /** A saved answer given again: counted, and what it saved, never stopping the answer. */
    private static function noteReuse(string $kind, array $hit): void
    {
        try {
            Db::run('UPDATE ai_cache SET hits = hits + 1, last_used_at = NOW() WHERE id = ?', [(int)$hit['id']]);
            Db::run(
                'INSERT INTO ai_usage (who, day, calls, input_tokens, output_tokens) VALUES (?, CURDATE(), 1, ?, ?)
                 ON DUPLICATE KEY UPDATE calls = calls + 1,
                     input_tokens = input_tokens + VALUES(input_tokens),
                     output_tokens = output_tokens + VALUES(output_tokens)',
                [mb_substr('saved:' . $kind, 0, 40), (int)$hit['tokens_in'], (int)$hit['tokens_out']]
            );
        } catch (PDOException $e) {
            error_log('AI cache count: ' . $e->getMessage());
        }
    }

    private static ?bool $cacheReady = null;

    /** Whether ai_cache has the columns of migration 096; before it, answers are kept as they always were. */
    public static function cacheReady(): bool
    {
        if (self::$cacheReady === null) {
            try {
                self::$cacheReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_cache' AND COLUMN_NAME = 'given'");
            } catch (PDOException $e) {
                self::$cacheReady = false;
            }
        }
        return self::$cacheReady;
    }

    /**
     * Drop cached answers for a question whose content changed. Called by
     * Question::save() and every other writer of what a student sees, so a
     * published update, a key put right or an AI fix never leaves an
     * explanation written for the old version.
     */
    public static function forgetQuestion(int $questionId): void
    {
        Db::run('DELETE FROM ai_cache WHERE question_id = ?', [$questionId]);
    }

    /** A passage edited: its questions' cached answers were written for the old text. */
    public static function forgetPassage(int $passageId): void
    {
        Db::run('DELETE c FROM ai_cache c JOIN questions q ON q.id = c.question_id WHERE q.passage_id = ?', [$passageId]);
    }

    /**
     * A student's answer as the cache knows it, so the same answer typed
     * another way finds the same explanation: blank is '', options are
     * their numbers in order ("1,3"), a number is written one way ("4",
     * not "4.0" or "04"). Anything else is kept as typed.
     */
    public static function answerKey(array $q, ?string $given): string
    {
        $g = trim((string)$given);
        if ($g === '') {
            return '';
        }
        if (($q['question_type'] ?? '') === 'numerical') {
            if (!is_numeric($g)) {
                return mb_substr($g, 0, 60);
            }
            // PHP writes a float with 14 significant digits: 4.0 is "4", 6.6e-34 stays "6.6E-34".
            $s = (string)(float)$g;
            return $s === '-0' ? '0' : $s;
        }
        $opts = parse_options($g);
        sort($opts);
        return $opts ? implode(',', array_unique($opts)) : mb_substr($g, 0, 60);
    }

    // ---- describing a question ---------------------------------------

    /** The question as text for a prompt. Figures cannot be sent, so they are flagged. */
    public static function describe(array $q, bool $withAnswer = true): string
    {
        $types = ['single' => 'single correct', 'multiple' => 'one or more correct', 'numerical' => 'numerical answer', 'passage' => 'passage based'];
        $out = 'Type: ' . ($types[$q['question_type']] ?? $q['question_type']) . "\n";
        $figs = 0;
        if (!empty($q['passage_id'])) {
            $p = Db::value('SELECT content FROM passages WHERE id = ?', [(int)$q['passage_id']]);
            if ($p) {
                $out .= 'Passage: ' . RichText::forAi((string)$p, $figs) . "\n";
            }
        }
        $out .= 'Question: ' . RichText::forAi((string)$q['question'], $figs) . "\n";
        if (!empty($q['image']) || $figs > 0) {
            $out .= "(The question has a figure that you cannot see. Say so if the answer depends on it.)\n";
        }
        if ($q['question_type'] !== 'numerical') {
            for ($i = 1; $i <= MAX_OPTIONS; $i++) {
                $t = trim((string)($q["option$i"] ?? ''));
                if ($t !== '' || !empty($q["option{$i}_image"])) {
                    $out .= '(' . option_letter($i) . ') ' . ($t !== '' ? $t : '[figure]') . "\n";
                }
            }
        }
        if ($withAnswer) {
            $out .= 'Correct answer: ' . ($q['question_type'] === 'numerical'
                ? (float)$q['numerical_answer'] . ' (tolerance ' . (float)$q['numerical_tolerance'] . ')'
                : implode(', ', array_map(static fn($n) => '(' . option_letter($n) . ')', parse_options((string)$q['correct_options'])))) . "\n";
            if (!empty($q['solution'])) {
                $out .= 'Teacher\'s solution: ' . RichText::forAi((string)$q['solution'], $figs) . "\n";
            }
        }
        return $out;
    }

    private static function given(array $q, ?string $given): string
    {
        if ($given === null || $given === '') {
            return 'The student left it blank.';
        }
        return 'The student answered: ' . ($q['question_type'] === 'numerical'
            ? $given
            : implode(', ', array_map(static fn($n) => '(' . option_letter($n) . ')', parse_options($given))));
    }

    private static function question(int $id): array
    {
        $q = Db::one('SELECT * FROM questions WHERE id = ?', [$id]);
        if (!$q) {
            throw new RuntimeException('That question no longer exists.');
        }
        return $q;
    }

    // ---- student helpers ------------------------------------------------

    /**
     * Why the student's answer was wrong and how to reach the right one.
     * Kept by question, answer (answerKey()) and language: every student who
     * gave the same answer in the same language reads the same explanation,
     * and only the first one's call is counted.
     */
    public static function explain(int $studentId, int $questionId, ?string $given): string
    {
        $q = self::question($questionId);
        $given = self::answerKey($q, $given);
        return self::cached('explain', self::explainKey($studentId, $questionId, $given), $questionId, function () use ($studentId, $q, $given) {
            return self::call('student:' . $studentId, self::system(
                self::fill('You are a patient {subject} tutor for students preparing for {exam}.', ...self::context($q)) . ' Explain why the student\'s answer is wrong (or why a blank cost them), the idea they missed, and the steps to the correct answer. Trust the given correct answer and the teacher\'s solution.',
                $studentId
            ), self::describe($q) . self::given($q, $given), true);
        }, ['given' => $given, 'lang' => self::languageCode($studentId)]);
    }

    private static function explainKey(int $studentId, int $questionId, string $given): string
    {
        return $questionId . '|' . $given . '|' . self::language($studentId);
    }

    /**
     * The explanation explain() already gave for this answer, from the cache,
     * without asking the model again; null when there is none. For "Ask a
     * teacher" after the AI, so the teacher sees what the student read. An
     * explanation kept before answers were written one way (1.103.0) is
     * found by the answer as typed.
     */
    public static function explainCached(int $studentId, int $questionId, ?string $given): ?string
    {
        try {
            $q = self::question($questionId);
        } catch (RuntimeException) {
            return null;
        }
        foreach (array_unique([self::answerKey($q, $given), trim((string)$given)]) as $g) {
            $hit = Db::value('SELECT content FROM ai_cache WHERE kind = ? AND cache_key = ?', ['explain', hash('sha256', self::explainKey($studentId, $questionId, $g))]);
            if ($hit !== null && $hit !== false) {
                return (string)$hit;
            }
        }
        return null;
    }

    /**
     * A student says the explanation they were given looks wrong. Found from
     * their own answer (the caller reads it from their closed paper), never
     * from an id the browser sends. Once per student and explanation, at
     * most FLAGS_PER_DAY a day, kept in ai_usage beside their calls; at
     * FLAG_DROP students the explanation is deleted, so the next student
     * who asks gets a new one. Staff see the count in the question bank.
     *
     * @return string what to tell the student
     * @throws RuntimeException with a message safe to show
     */
    public static function flagExplain(int $studentId, int $questionId, ?string $given): string
    {
        if (!self::cacheReady()) {
            throw new RuntimeException('This cannot be reported yet. Ask a teacher instead.');
        }
        $q = self::question($questionId);
        $row = Db::one('SELECT id FROM ai_cache WHERE kind = ? AND cache_key = ?',
            ['explain', hash('sha256', self::explainKey($studentId, $questionId, self::answerKey($q, $given)))]);
        if (!$row) {
            throw new RuntimeException('There is no explanation to report. Press "Why? Explain with AI" first.');
        }
        $id = (int)$row['id'];
        $mine = 'aiflag:' . $studentId . ':' . $id;
        if (Db::value('SELECT 1 FROM ai_usage WHERE who = ? LIMIT 1', [$mine])) {
            return 'You have already told us. A teacher will look at it.';
        }
        $today = (int)Db::value('SELECT COUNT(*) FROM ai_usage WHERE who LIKE ? AND day = CURDATE()', ['aiflag:' . $studentId . ':%']);
        if ($today >= self::FLAGS_PER_DAY) {
            throw new RuntimeException('You have reported enough explanations for today. Ask a teacher instead.');
        }
        Db::run('INSERT IGNORE INTO ai_usage (who, day, calls) VALUES (?, CURDATE(), 1)', [$mine]);
        Db::run('UPDATE ai_cache SET flags = LEAST(flags + 1, 255), flagged_at = NOW() WHERE id = ?', [$id]);
        $gone = Db::run('DELETE FROM ai_cache WHERE id = ? AND flags >= ?', [$id, self::FLAG_DROP])->rowCount() > 0;
        return $gone
            ? 'Thank you. Another student said the same, so this explanation has been removed. The next student who asks gets a new one.'
            : 'Thank you. A teacher will look at it. If one more student says the same, a new explanation is written.';
    }

    // ---- saved explanations, for staff (qbank/ai_explanations.php) -------------

    /**
     * Saved "Explain with AI" answers of bank questions, newest or most
     * reused first. Nothing here names a student: an explanation is kept by
     * question, answer and language only.
     *
     * @param array{show?:string,q?:int,sort?:string} $f show: 'flagged' or ''
     * @return array{rows:list<array>,total:int}
     */
    public static function savedExplanations(array $f, int $page = 1, int $per = 30): array
    {
        $where = ["c.kind = 'explain'"];
        $args = [];
        if (($f['show'] ?? '') === 'flagged') {
            $where[] = 'c.flags > 0';
        }
        if (!empty($f['q'])) {
            $where[] = 'c.question_id = ?';
            $args[] = (int)$f['q'];
        }
        $sql = 'FROM ai_cache c JOIN questions q ON q.id = c.question_id JOIN chapters ch ON ch.id = q.chapter_id WHERE ' . implode(' AND ', $where);
        $total = (int)Db::value("SELECT COUNT(*) $sql", $args);
        $order = match ($f['sort'] ?? '') {
            'used'  => 'c.hits DESC, c.id DESC',
            default => (($f['show'] ?? '') === 'flagged' ? 'c.flagged_at DESC, ' : '') . 'c.id DESC',
        };
        $rows = Db::all("SELECT c.id, c.question_id, c.content, c.given, c.lang, c.hits, c.last_used_at, c.flags, c.flagged_at, c.created_at,
                                q.question_type, q.question, q.correct_options, q.numerical_answer, q.numerical_tolerance, ch.name AS chapter_name
                           $sql ORDER BY $order LIMIT " . max(1, $per) . ' OFFSET ' . (max(1, $page) - 1) * max(1, $per), $args);
        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array{all:int,flagged:int} of one question, or of all with 0 */
    public static function savedCounts(int $questionId = 0): array
    {
        $r = Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(c.flags > 0), 0) AS f FROM ai_cache c JOIN questions q ON q.id = c.question_id
                       WHERE c.kind = 'explain'" . ($questionId > 0 ? ' AND c.question_id = ?' : ''), $questionId > 0 ? [$questionId] : []);
        return ['all' => (int)($r['n'] ?? 0), 'flagged' => (int)($r['f'] ?? 0)];
    }

    /** "Left blank", "(b)", "(a), (c)" or "4.5": the answer an explanation was written for. */
    public static function givenWords(array $q, ?string $given): string
    {
        $g = (string)$given;
        if ($g === '') {
            return 'Left blank';
        }
        if (($q['question_type'] ?? '') === 'numerical') {
            return $g;
        }
        $opts = parse_options($g);
        return $opts ? implode(', ', array_map(static fn(int $n): string => '(' . option_letter($n) . ')', $opts)) : $g;
    }

    /** Staff: delete one saved explanation; the next student who asks gets a new one. */
    public static function dropSaved(int $id): bool
    {
        return Db::run("DELETE FROM ai_cache WHERE id = ? AND kind = 'explain'", [$id])->rowCount() > 0;
    }

    /** Staff: a reported explanation read and found fine; its reports are cleared. */
    public static function clearFlags(int $id): bool
    {
        return Db::run("UPDATE ai_cache SET flags = 0, flagged_at = NULL WHERE id = ? AND kind = 'explain'", [$id])->rowCount() > 0;
    }

    /**
     * Saved answers given again in the last $days days (0: today), with the
     * tokens they would have cost: what reusing them saved.
     *
     * @return array{answers:int,tin:int,tout:int}
     */
    public static function savedUse(int $days): array
    {
        $r = Db::one("SELECT COALESCE(SUM(calls), 0) AS n, COALESCE(SUM(input_tokens), 0) AS tin, COALESCE(SUM(output_tokens), 0) AS tout
                        FROM ai_usage WHERE who LIKE 'saved:%' AND day >= CURDATE() - INTERVAL " . max(0, min($days, 400)) . ' DAY');
        return ['answers' => (int)($r['n'] ?? 0), 'tin' => (int)($r['tin'] ?? 0), 'tout' => (int)($r['tout'] ?? 0)];
    }

    /** A first answer to a doubt, before the teacher gets to it. */
    public static function doubtReply(int $studentId, int $questionId, string $doubt): ?string
    {
        $q = self::question($questionId);
        return self::call('student:' . $studentId, self::system(
            self::fill('You are a {subject} tutor', ...self::context($q)) . ' answering a student\'s doubt about a question they have already attempted. Answer the doubt directly. If the doubt cannot be answered without the figure, say so and suggest asking the teacher.',
            $studentId
        ), self::describe($q) . "\nThe student's doubt: " . mb_substr($doubt, 0, 2000), true);
    }

    /**
     * The AI teacher's own page (lib/AiTutor.php): an answer to any study
     * question the student types, with an optional photo of it. Earlier
     * turns of the same conversation come as [['role' => 'student'|'ai',
     * 'body' => ...], ...]. Never cached (each question is the student's
     * own) and counted against their daily answers like every helper.
     *
     * @param array{mime:string,data:string}|null $photo
     * @throws RuntimeException with a message safe to show a student
     */
    public static function tutor(int $studentId, array $history, string $question, ?array $photo, string $subject, string $chapter): string
    {
        if (!self::enabled()) {
            throw new RuntimeException('The AI teacher is switched off.');
        }
        if (self::remaining($studentId) <= 0) {
            throw new RuntimeException('You have used today\'s AI answers. They reset tomorrow.');
        }
        [$known, $exam] = self::studentContext($studentId);
        $subject = $subject !== '' ? $subject : $known;
        $role = self::fill('You are a patient {subject} teacher for a student preparing for {exam}.', $subject, $exam)
            . ' The student asks you a study question in their own words' . ($photo ? ', with a photo of it' : '') . '.'
            . ' Explain the idea first, then solve it step by step, and end with the answer and one line on how to check it.'
            . ' If the photo or question is unclear, say what you cannot read instead of guessing.'
            . ' If it is not about studies, say kindly that you only help with studies.'
            . ' Never ask for or repeat personal details. You are an AI, not their teacher: when unsure, say so and suggest asking their teacher.';
        $lines = [];
        if ($chapter !== '') {
            $lines[] = 'Chapter: ' . $chapter;
        }
        if ($history) {
            $lines[] = 'Earlier in this conversation:';
            foreach ($history as $h) {
                $lines[] = ($h['role'] === 'ai' ? 'You: ' : 'Student: ') . mb_substr((string)$h['body'], 0, 1500);
            }
            $lines[] = '';
        }
        $lines[] = 'The student asks: ' . ($question !== '' ? mb_substr($question, 0, 2000) : 'Please solve the question in the photo.');

        $provider = self::provider();
        $r = AiClient::call($provider, self::model($provider, true), self::system($role, $studentId), implode("\n", $lines), [
            'max_tokens' => 1500,
            'images'     => $photo ? [$photo] : [],
            'timeout'    => 60,
            'switch_on_timeout' => true,
            'who'        => 'student:' . $studentId,
        ]);
        if (!$r['ok'] || trim($r['text']) === '') {
            // The provider's own words may name keys and settings; the student gets a plain line.
            error_log('AI teacher failed: ' . (string)$r['error']);
            throw new RuntimeException('The AI teacher could not answer just now. Please try again in a minute.');
        }
        return trim($r['text']);
    }

    /** A short note on one finished paper. Cached per attempt. */
    public static function testSummary(int $studentId, array $attempt, array $report): string
    {
        return self::cached('summary', 'attempt:' . (int)$attempt['id'] . '|' . self::language($studentId), null, function () use ($studentId, $attempt, $report) {
            $lines = [
                'Score: ' . (float)$attempt['score'] . ' out of ' . (float)$attempt['max_score'],
                'Correct ' . (int)$attempt['correct_count'] . ', part right ' . (int)$attempt['partial_count']
                    . ', wrong ' . (int)$attempt['wrong_count'] . ', of ' . (int)$attempt['total_questions'] . ' questions.',
                'Time taken: ' . (int)round($report['taken'] / 60) . ' minutes.',
                // Each count is wrong and part-right answers together.
                'Rushed, not fully right: ' . $report['lost']['rushed'][0] . ' questions; took time, not fully right: '
                    . $report['lost']['concept'][0] . '; guessed, not fully right: ' . $report['lost']['guess'][0] . '.',
            ];
            foreach ($report['chapters'] as $c) {
                $lines[] = 'Chapter ' . $c['name'] . ': ' . (int)$c['correct'] . ' right, ' . (int)$c['wrong'] . ' wrong, '
                    . (int)$c['skipped'] . ' skipped, ' . (int)round($c['time'] / 60) . ' min.';
            }
            return self::call('student:' . $studentId, self::system(
                self::fill('You are a coach reviewing one {subject} test for a student preparing for {exam}.', ...self::attemptContext($attempt)) . ' In at most 6 short lines: what went well, the biggest leak of marks, and two concrete things to do before the next test. Use only the numbers given.',
                $studentId
            ), implode("\n", $lines), false, 500);
        });
    }

    /** A week's plan from the student's own numbers. Cached per student per day. */
    public static function studyPlan(int $studentId): string
    {
        return self::cached('plan', 'student:' . $studentId . '|' . date('Y-m-d') . '|' . self::language($studentId), null, function () use ($studentId) {
            $chapters = Db::all(
                "SELECT c.name, COUNT(*) AS attempted, SUM(aa.result = 'correct') AS correct,
                        ROUND(AVG(NULLIF(aa.time_spent_sec, 0))) AS avg_sec
                   FROM attempt_answers aa
                   JOIN quiz_attempts a ON a.id = aa.attempt_id
                   JOIN questions q ON q.id = aa.question_id
                   JOIN chapters c ON c.id = q.chapter_id
                  WHERE a.student_id = ? AND a.status <> 'in_progress' AND aa.result <> 'unattempted' AND " . Attempt::shownSql('a') . "
                  GROUP BY c.id, c.name ORDER BY attempted DESC LIMIT 25",
                [$studentId]
            );
            if (!$chapters) {
                throw new RuntimeException('Take a few tests first, so the plan has something to go on.');
            }
            $goal = (int)Db::value('SELECT daily_goal FROM students WHERE id = ?', [$studentId]);
            $lines = ["Daily goal: $goal questions."];
            foreach ($chapters as $c) {
                $lines[] = $c['name'] . ': ' . (int)$c['correct'] . ' of ' . (int)$c['attempted'] . ' right, about '
                    . (int)$c['avg_sec'] . ' s a question.';
            }
            return self::call('student:' . $studentId, self::system(
                self::fill('You are a coach making a 7-day {subject} practice plan for a student preparing for {exam}.', ...self::studentContext($studentId)) . ' It is made from their accuracy by chapter. Day by day, one line each: which chapters, how many questions, and one tip. Weak chapters first, but keep strong ones warm.',
                $studentId
            ), implode("\n", $lines), false, 700);
        });
    }

    /**
     * A new practice question like one the student got wrong. Kept out of
     * the bank: no teacher has checked it.
     *
     * @return int ai_questions id
     */
    public static function similarQuestion(int $studentId, int $questionId): int
    {
        $q = self::question($questionId);
        $raw = self::call('student:' . $studentId,
            self::fill('You write {subject} multiple-choice practice questions for students preparing for {exam}.', ...self::context($q)) . ' Reply with JSON only, no other text: '
            . '{"question": "...", "options": ["...","...","...","..."], "correct": 1, "explanation": "..."} '
            . 'where correct is the 1-based index of the single right option. Use LaTeX between single dollar signs for maths. '
            . 'Check your arithmetic carefully; the answer must be exactly right. ' . self::language($studentId) . ' for the explanation only.',
            "Write one new question that tests the same idea as this one, with different numbers or situation:\n" . self::describe($q),
            true, 900
        );
        $json = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true);
        if (!is_array($json) || empty($json['question']) || !is_array($json['options'] ?? null)
            || count($json['options']) < 2 || !isset($json['correct'])
            || (int)$json['correct'] < 1 || (int)$json['correct'] > count($json['options'])) {
            throw new RuntimeException('The AI helper could not make a usable question this time. Please try again.');
        }
        $payload = [
            'question'    => (string)$json['question'],
            'options'     => array_values(array_map('strval', array_slice($json['options'], 0, 6))),
            'correct'     => (int)$json['correct'],
            'explanation' => (string)($json['explanation'] ?? ''),
        ];
        return Db::insert('ai_questions', [
            'source_question_id' => $questionId,
            'student_id'         => $studentId,
            'payload'            => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
    }

    // ---- staff helpers --------------------------------------------------

    /** A worked solution for a teacher to check and edit. */
    public static function solutionDraft(int $staffId, array $q): string
    {
        return self::call('staff:' . $staffId, self::system(
            self::fill('You are an experienced {subject} teacher writing the worked solution printed under a question for students preparing for {exam}.', ...self::context($q)) . ' Numbered steps, final answer on the last line. Use the given correct answer; if you think it is wrong, say so on the first line.'
        ), self::describe($q), true, 1200);
    }

    /** Problems a careful editor would flag before the question goes live. */
    public static function checkQuestion(int $staffId, array $q): string
    {
        return self::call('staff:' . $staffId, self::fill('You review {subject} MCQs for a question bank for {exam}.', ...self::context($q)) . ' List only real problems, one per line, starting with "- ": wrong or doubtful answer key, missing data, ambiguous wording, broken LaTeX, options that repeat, the wrong question type, a figure that seems needed but is missing. If there is nothing wrong, reply exactly "No problems found." Reply in English.',
            self::describe($q), true, 700);
    }

    /**
     * Suggested difficulty and chapter.
     *
     * @param array<int,string> $chapters id => name
     * @return array{difficulty:?string,chapter_id:?int,reason:string}
     */
    public static function suggestTags(int $staffId, array $q, array $chapters): array
    {
        $list = '';
        foreach ($chapters as $id => $name) {
            $list .= "$id: $name\n";
        }
        $raw = self::call('staff:' . $staffId,
            self::fill('You classify {subject} questions for a question bank for {exam}.', ...self::context($q)) . ' Reply with JSON only: {"difficulty":"easy|medium|hard","chapter_id":<id from the list>,"reason":"one short sentence"}.',
            self::describe($q) . "\nChapters:\n" . $list, false, 300
        );
        $json = json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw)), true) ?: [];
        $diff = in_array($json['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $json['difficulty'] : null;
        $cid  = isset($json['chapter_id'], $chapters[(int)$json['chapter_id']]) ? (int)$json['chapter_id'] : null;
        return ['difficulty' => $diff, 'chapter_id' => $cid, 'reason' => (string)($json['reason'] ?? '')];
    }

    /**
     * A plan's description, rewritten for students from the admin's draft
     * and what the plan really includes. It fills the box; the admin saves.
     * Nothing about a student is sent, only the plan.
     */
    public static function planDescription(int $staffId, string $name, string $draft, array $features, int $days, string $price): string
    {
        return trim(self::call('staff:' . $staffId,
            'You write the short description shown on a paid plan\'s card on an Indian coaching institute\'s online test website. The institute teaches: ' . SiteProfile::about() . '. '
            . 'Write 2 or 3 plain, friendly sentences in English that a student and a parent understand at once. Say only what the plan includes, from the list given; '
            . 'never promise marks, ranks, results or anything not in the list. No exclamation marks, no emoji, no headings, no price, no quotation marks. Reply with the description only.',
            "Plan: $name\nPrice: $price for $days days\nIncludes:\n- " . implode("\n- ", $features)
            . "\n\nThe admin's draft (keep its meaning, improve the wording):\n" . ($draft !== '' ? $draft : '(none)'),
            false, 300));
    }

    /**
     * A first draft of a blog post from the admin's title and notes, in
     * the blog's own Markdown (lib/Blog.php). It fills the editor; the
     * admin reads, corrects and presses Save. Nothing about a student is
     * sent.
     *
     * @return array{summary:string, body:string}
     */
    public static function blogDraft(int $staffId, string $title, string $notes, string $category): array
    {
        $text = self::call('staff:' . $staffId,
            'You write articles for the blog of an Indian coaching institute. It teaches: ' . SiteProfile::about() . '. '
            . 'Its website gives online tests for ' . (SiteProfile::listWords(array_column(Course::all(true), 'short_name')) ?: 'its courses') . '. '
            . 'Write in clear British-neutral English for its students and their parents: practical, accurate, calm. No exclamation marks, no emoji, no hype. '
            . 'Never invent facts about the institute, results, toppers, teachers, years or numbers of students. Exam facts must be ones you are sure of; '
            . 'where a pattern changes year to year, say so and tell the reader to check the official bulletin. '
            . 'Format: the first line is "SUMMARY: " followed by one or two sentences (under 280 characters) for search results. Then a blank line, then the article: '
            . '700 to 1100 words, starting with a short paragraph that answers the title directly, then sections with "## " headings phrased as questions where natural, '
            . 'short paragraphs, "- " bullet lists, "1. " numbered steps, **bold** for key terms, and maths in LaTeX between single dollar signs like $v = u + at$. '
            . 'No tables, no HTML, no links, no title line (the title is shown separately). End with a short section "## Key points" as a bullet list.',
            "Title: $title\nCategory: " . ($category !== '' ? $category : '(none)') . "\nThe admin's notes (follow them):\n" . ($notes !== '' ? $notes : '(none)'),
            true, 3000);
        $summary = '';
        if (preg_match('/^\s*SUMMARY:\s*(.+?)\R/su', $text, $m)) {
            $summary = trim($m[1]);
            $text = (string)substr($text, strlen($m[0]));
        }
        return ['summary' => mb_substr($summary, 0, Blog::SUMMARY_MAX), 'body' => trim($text)];
    }

    /**
     * A cover picture for a study note (lib/Notes.php), as SVG: a flat
     * drawing about the topic with the note's title on it. Only the note's
     * title, description and where it is filed are sent. The caller cleans
     * it with SvgSanitizer and shows it; nothing is kept until a person
     * presses "Use this cover".
     */
    public static function noteCover(int $staffId, array $note, string $hue): string
    {
        return self::call('staff:' . $staffId,
            'You design cover pictures for study notes on an Indian coaching institute\'s website, as a single SVG. '
            . 'Rules: <svg> with viewBox="0 0 800 600" width="800" height="600". Use only svg, g, path, line, polyline, polygon, rect, circle, ellipse, text and tspan; '
            . 'no gradients, patterns, filters, images, style elements, CSS classes, scripts or links. '
            . 'Start with a rect filling the whole picture as the background. Use three or four calm, flat colours that go together, based on ' . $hue . ', with enough contrast for the text. '
            . 'Draw a simple, clean illustration of the topic from basic shapes (the idea of the topic, recognisable at a small size) in the right half (x from 440 to 760). '
            . 'The text goes in the left half (x from 48 to 420) and nothing of the drawing may cross it. '
            . 'Write the title exactly as given, in a bold sans-serif (font-family="Arial, sans-serif"), 36 to 48 high, split over at most four lines with tspan, '
            . 'each line under 16 characters so it stays in the left half. Above it, in small capitals (font-size 20), write the label exactly as given. '
            . 'No other words, no numbers that are not in the title, no logos, no people\'s faces. Keep it under 12000 characters. Reply with the SVG only, no explanation, no code fence.',
            'Title: ' . $note['title'] . "\n"
            . 'Label: ' . mb_strtoupper((string)$note['subject_name']) . "\n"
            . 'Chapter: ' . ($note['chapter_name'] ?? $note['subject_name']) . ' (' . $note['class_name'] . ")\n"
            . 'About: ' . ((string)($note['description'] ?? '') !== '' ? $note['description'] : '(not given)'),
            true, 6000);
    }

    /**
     * A first draft of a course's public page (lib/CoursePage.php): heading,
     * summary, the blog's Markdown body, facts and FAQ. Only the course's
     * names, subjects, this site's practice marking and the admin's notes
     * are sent; nothing about a student. It fills the form and saves
     * nothing; the admin checks every fact and enters the date before the
     * page can be published.
     *
     * @return array{headline:string,summary:string,body:string,facts:list<array{0:string,1:string}>,faq:list<array{0:string,1:string}>}
     */
    public static function coursePageDraft(int $staffId, int $courseId, string $notes): array
    {
        $c = Course::byId($courseId);
        if (!$c) {
            throw new RuntimeException('That course is no longer here.');
        }
        $subjects = array_column(Course::subjects($courseId), 'name');
        $known = '';
        foreach (CoursePage::starter($courseId)['facts'] ?? [] as [$label, $value]) {
            $known .= "- $label: $value\n";
        }
        $raw = self::call('staff:' . $staffId,
            'You write the public page for one course on the online test website of an Indian coaching institute. The institute teaches: ' . SiteProfile::about() . '. '
            . 'Students practise chapter by chapter and sit full mock papers on an exam-style screen, timed and marked by the server. '
            . 'Write in clear British-neutral English for students and their parents: practical, accurate, calm. No exclamation marks, no emoji, no hype. '
            . 'Never invent facts about the institute, results, toppers, teachers or numbers of students. State an exam fact (who conducts it, number of questions, time, marking, mode) only when you are sure of it for the most recent exam; '
            . 'where it changes from year to year, say so and tell the reader to check the official notice. Leave out anything you are unsure of. '
            . 'Reply with JSON only, no other text: {"headline": "...", "summary": "...", "body": "...", "facts": [["Label", "Value"]], "faq": [["Question", "Answer"]]}. '
            . 'headline: under 90 characters, what a student would search for. summary: one or two sentences under 280 characters. '
            . 'body: 400 to 800 words in Markdown: a first paragraph that says what the exam or class is, then sections with "## " headings, short paragraphs, "- " lists; no tables, no HTML, no links, no title line. '
            . 'facts: up to 6 short label and value pairs about the exam itself (label under 30 characters, value under 60). faq: 3 to 6 questions students ask, each answered in two or three sentences.',
            'Course: ' . $c['name'] . "\nShort name: " . $c['short_name'] . "\nGroup: " . ($c['group_label'] ?: '(none)')
            . "\nSubjects taught here: " . ($subjects ? implode(', ', $subjects) : '(not given)')
            . ($known !== '' ? "\nTrue of this site:\n" . $known : '')
            . "\nThe admin's notes (follow them):\n" . ($notes !== '' ? $notes : '(none)'),
            true, 3500);
        $json = json_decode(trim((string)preg_replace('/^```(?:json)?|```$/m', '', $raw)), true);
        if (!is_array($json) || empty($json['body']) || !is_string($json['body'])) {
            throw new RuntimeException('The AI did not write a usable draft this time. Try again, or add notes.');
        }
        $pairs = static function ($list, int $max, int $a, int $b): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $p) {
                if (is_array($p) && count($p) >= 2 && is_scalar($p[0]) && is_scalar($p[1]) && trim((string)$p[0]) !== '' && trim((string)$p[1]) !== '') {
                    $out[] = [mb_substr(trim((string)$p[0]), 0, $a), mb_substr(trim((string)$p[1]), 0, $b)];
                }
            }
            return array_slice($out, 0, $max);
        };
        return [
            'headline' => mb_substr(trim((string)($json['headline'] ?? '')), 0, CoursePage::HEADLINE_MAX),
            'summary'  => mb_substr(trim((string)($json['summary'] ?? '')), 0, CoursePage::SUMMARY_MAX),
            'body'     => trim((string)$json['body']),
            'facts'    => $pairs($json['facts'] ?? [], CoursePage::FACTS_MAX, 40, 80),
            'faq'      => $pairs($json['faq'] ?? [], CoursePage::FAQ_MAX, 200, 1500),
        ];
    }

    /** Whether a student's report that a question is wrong looks right. */
    public static function reportOpinion(int $staffId, array $q, string $reason, ?string $note): string
    {
        return self::call('staff:' . $staffId, self::fill('You help a {subject} teacher', ...self::context($q)) . ' triage a student\'s report that a question in the bank is wrong. Say in 3 lines or fewer whether the report looks right, and what exactly should be fixed. Reply in English.',
            self::describe($q) . "\nReport reason: $reason\nStudent's note: " . ($note ?: '(none)'), true, 500);
    }

    /** A plain summary of a batch's numbers for staff. */
    public static function batchSummary(int $staffId, string $batchName, array $chapterRows, array $totals): string
    {
        $lines = ["Batch: $batchName", 'Students who took tests: ' . (int)$totals['students'] . ', tests: ' . (int)$totals['tests']
            . ', average score: ' . round((float)$totals['avg_pct']) . '%.'];
        foreach ($chapterRows as $c) {
            $lines[] = $c['name'] . ': ' . (int)$c['correct'] . ' of ' . (int)$c['attempted'] . ' answers right.';
        }
        return self::call('staff:' . $staffId, 'You summarise a coaching batch\'s test results for the teacher. In at most 8 short lines: the overall picture, the weakest chapters with numbers, and what to teach or test next. Use only the numbers given. Reply in English.',
            implode("\n", $lines), false, 600);
    }
}
