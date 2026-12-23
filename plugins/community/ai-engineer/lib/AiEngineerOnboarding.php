<?php
declare(strict_types=1);

/**
 * Onboarding: the first week of a new engineer, in six plain questions.
 *
 * Not every administrator has a handover document written down, but almost
 * everyone can answer "what do you do, who calls, what must not break" out
 * loud. So the engineer asks, one question at a time, and writes the answers
 * into the onboarding brief he would otherwise be given. The user does not
 * need telecom words: every question is about the business and the phones.
 *
 * Answers land in a marked section of the brief as they arrive, so a lost
 * session loses no knowledge. Re-running "onboard me" skips answered questions.
 * A real question is answered normally while the interview waits.
 */

require_once __DIR__ . '/AiEngineerKnowledge.php';
AiEngineer::ensureAuditLog();

final class AiEngineerOnboarding
{
    public const SESSION_KEY = 'ai_engineer_onboarding';
    public const MAX_ANSWER = 1200;
    private const SECTION = 'onboarding';

    /** @return array<string, array{title: string, q: string}> */
    public static function questions(): array
    {
        return [
            'business' => [
                'title' => 'The business',
                'q' => 'What does your business do, and who calls you (customers, patients, staff, suppliers)?',
            ],
            'hours' => [
                'title' => 'Hours and time zone',
                'q' => 'What are your opening hours, time zone and holidays? When is a missed call most costly?',
            ],
            'flows' => [
                'title' => 'The lines that matter',
                'q' => 'Which phone numbers matter most, and what must happen when someone calls one of them (for example sales, emergency, on-call, reception)?',
            ],
            'carriers' => [
                'title' => 'Phone companies and network',
                'q' => 'Which phone company or SIP provider carries your calls, and is there anything unusual about your network or firewall?',
            ],
            'people' => [
                'title' => 'People and approvals',
                'q' => 'Who should be called for what, and who approves a change to the phone system?',
            ],
            'good' => [
                'title' => 'What good looks like',
                'q' => 'How do you know the phones are working well? What is your worst recurring phone problem?',
            ],
        ];
    }

    public static function active(): bool
    {
        return is_array($_SESSION[self::SESSION_KEY] ?? null);
    }

    /** @return array{active: bool, step: int, answered: int, total: int} */
    public static function status(): array
    {
        $state = self::state();
        return [
            'active' => $state !== null,
            'step' => $state !== null ? (int) ($state['step'] ?? 0) + 1 : 0,
            'answered' => count(self::saved()),
            'total' => count(self::questions()),
        ];
    }

    /** @return array<string, string> answers already written into the brief */
    public static function saved(): array
    {
        $body = AiEngineerKnowledge::section(self::SECTION);
        if ($body === '') {
            return [];
        }
        $out = [];
        if (preg_match_all('/^### ([a-z0-9_]+) — .*?\R(.+?)(?=\R### |\z)/ms', $body, $m, PREG_SET_ORDER)) {
            foreach ($m as $row) {
                if (isset(self::questions()[$row[1]])) {
                    $out[$row[1]] = trim($row[2]);
                }
            }
        }
        return $out;
    }

    public static function cancel(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * One chat message. Returns the engineer's reply when onboarding handled it,
     * or null when the message is an ordinary question for the model.
     */
    public static function handle(string $q): ?string
    {
        $q = trim($q);
        if ($q === '') {
            return null;
        }
        $admin = AiEngineerActions::isAdmin();

        if (self::active()) {
            if (!$admin) {
                return null;
            }
            if (preg_match('/^(later|pause|stop|enough)\b/i', $q)) {
                return self::pause();
            }
            if (self::looksLikeQuestion($q)) {
                return null;
            }
            return self::take($q);
        }

        if (!self::looksLikeStart($q)) {
            return null;
        }
        if (!$admin) {
            return 'Only an administrator can start onboarding.';
        }
        return self::start();
    }

    public static function start(): string
    {
        if (!AiEngineerActions::isAdmin()) {
            return 'Only an administrator can start onboarding.';
        }
        $saved = self::saved();
        $keys = array_values(array_filter(
            array_keys(self::questions()),
            static fn(string $key): bool => !isset($saved[$key])
        ));
        if ($keys === []) {
            return 'The onboarding brief already has all six answers. You can edit it or upload a file on the AI Engineer page.';
        }
        $_SESSION[self::SESSION_KEY] = [
            'keys' => $keys,
            'step' => 0,
            'answers' => $saved,
            'started' => time(),
        ];
        writeAuditLog('ai-engineer', 'onboarding', 0,
            'Onboarding conversation started (' . count($keys) . ' questions)',
            'create', $_SESSION['user_id'] ?? null);
        return self::prompt();
    }

    public static function prompt(): string
    {
        $state = self::state();
        if ($state === null) {
            return '';
        }
        return "Let us write the handover for this phone system together. I will ask six short questions, one at a time. "
            . "You can type \"later\" to pause, or \"skip\" to skip a question. Your answers go into the onboarding brief."
            . "\n\n" . self::ask((int) $state['step']);
    }

    public static function looksLikeStart(string $q): bool
    {
        if (preg_match('/^\s*(what|how|why|where|who|when|which|is|are|does|do|did|can|could|should|would)\b/i', $q)) {
            return false;
        }
        return (bool) preg_match('/\b(onboard(ing)?|induction|orientation|handover)\b/i', $q);
    }

    private static function looksLikeQuestion(string $q): bool
    {
        if (str_ends_with(rtrim($q), '?')) {
            return true;
        }
        return (bool) preg_match(
            '/^\s*(what|how|why|where|who|when|which|is|are|was|does|do|did|can|could|should|would|show|tell|check|explain)\b/i',
            $q
        );
    }

    /** @return array{keys: array<int, string>, step: int, answers: array<string, string>, started: int}|null */
    private static function state(): ?array
    {
        $state = $_SESSION[self::SESSION_KEY] ?? null;
        return is_array($state) ? $state : null;
    }

    private static function take(string $q): string
    {
        $state = self::state();
        $key = $state['keys'][$state['step']] ?? null;
        if ($key === null) {
            $answers = $state['answers'] ?? [];
            self::cancel();
            return self::finish($answers);
        }
        if (preg_match('/^(skip|pass|next)\b/i', $q)) {
            $state['step'] = (int) $state['step'] + 1;
            if ($state['step'] >= count($state['keys'])) {
                self::cancel();
                return self::finish($state['answers']);
            }
            $_SESSION[self::SESSION_KEY] = $state;
            return "Skipped.\n\n" . self::ask($state['step']);
        }
        $answer = self::clean($q);
        if ($answer === '') {
            return "I did not catch that. " . self::ask((int) $state['step']);
        }
        $state['answers'][$key] = $answer;
        $state['step'] = (int) $state['step'] + 1;
        $_SESSION[self::SESSION_KEY] = $state;
        self::write($state['answers']);

        if ($state['step'] < count($state['keys'])) {
            $acks = ['Thank you, that helps.', 'Got it.', 'Noted, thank you.'];
            return $acks[$state['step'] % 3] . "\n\n" . self::ask($state['step']);
        }
        $answers = $state['answers'];
        self::cancel();
        return self::finish($answers);
    }

    private static function pause(): string
    {
        $count = count(self::state()['answers'] ?? []);
        self::cancel();
        return $count > 0
            ? sprintf('Paused. %d answer(s) are saved in the onboarding brief; type "onboard me" to continue.', $count)
            : 'Paused. Type "onboard me" when you want to continue.';
    }

    private static function ask(int $step): string
    {
        $state = self::state();
        $key = $state['keys'][$step] ?? null;
        if ($key === null) {
            return '';
        }
        $def = self::questions()[$key];
        $allKeys = array_keys(self::questions());
        $number = (int) array_search($key, $allKeys, true) + 1;
        return sprintf('Question %d of %d: %s', $number, count($allKeys), $def['q']);
    }

    private static function clean(string $raw): string
    {
        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw);
        return mb_substr($raw, 0, self::MAX_ANSWER);
    }

    /** @param array<string, string> $answers */
    private static function block(array $answers): string
    {
        $name = trim((string) ($_SESSION['username'] ?? ''));
        $out = 'Recorded by ' . ($name !== '' ? $name : 'an administrator') . ' on ' . date('Y-m-d') . ' in the onboarding conversation.';
        foreach (self::questions() as $key => $def) {
            if (!isset($answers[$key]) || $answers[$key] === '') {
                continue;
            }
            $out .= "\n### " . $key . ' — ' . $def['title'] . "\n" . $answers[$key] . "\n";
        }
        return $out;
    }

    /** @param array<string, string> $answers */
    private static function write(array $answers): bool
    {
        if ($answers === []) {
            return true;
        }
        try {
            AiEngineerKnowledge::mergeSection(self::SECTION, 'Onboarding answers', self::block($answers));
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @param array<string, string> $answers */
    private static function finish(array $answers): string
    {
        $wrote = self::write($answers);
        $qs = self::questions();
        $answered = 0;
        $missing = [];
        foreach ($qs as $key => $def) {
            if (isset($answers[$key]) && $answers[$key] !== '') {
                $answered++;
            } else {
                $missing[] = strtolower($def['title']);
            }
        }
        writeAuditLog('ai-engineer', 'onboarding', 0,
            'Onboarding conversation finished (' . $answered . ' of ' . count($qs) . ' answered)',
            'update', $_SESSION['user_id'] ?? null);
        AiEngineerKnowledge::append('Onboarding conversation finished', [
            $answered . ' of ' . count($qs) . ' answers' . ($wrote ? ', written to the brief' : ', NOT written to the brief'),
        ]);

        $out = sprintf('Onboarding finished: %d of %d answers are in the onboarding brief.', $answered, count($qs));
        if ($missing !== []) {
            $out .= ' Still open: ' . implode(', ', $missing) . '. You can add them in the brief later.';
        }
        if (!$wrote) {
            $out .= ' The brief could not be saved; ask an administrator to check the plugin storage.';
        }
        return $out;
    }
}
