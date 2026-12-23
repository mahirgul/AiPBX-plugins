<?php
declare(strict_types=1);

/**
 * How ready is the engineer, really?
 *
 * The model is already there. The bottleneck is what the engineer has been
 * told. A new engineer with two good maps (what the business is, what the
 * system is attached to) beats a better model with neither. This turns the
 * handover into a number the administrator can act on: 0-100, shown as a
 * temperature. Local and cheap: storage reads only, no model call.
 *
 *   50  business brief (six onboarding answers, or a substantial file)
 *   35  systems map (sections of the template, or a substantial file)
 *   15  the engineers' own notes (AGENTS.md)
 */

require_once __DIR__ . '/AiEngineerKnowledge.php';
require_once __DIR__ . '/AiEngineerOnboarding.php';

final class AiEngineerReadiness
{
    public const BUSINESS_MAX = 50;
    public const SYSTEMS_MAX = 35;
    public const NOTES_MAX = 15;

    /** @return array{score: int, temperature: string, missing: list<string>, parts: list<array<string, mixed>>} */
    public static function report(): array
    {
        $answered = count(AiEngineerOnboarding::saved());
        if ($answered > 0) {
            $answered = min(6, $answered);
            $business = (int) round(self::BUSINESS_MAX * $answered / 6);
            $businessDetail = sprintf('%d of 6 onboarding answers (or partial brief)', $answered);
            $businessDone = $business >= self::BUSINESS_MAX;
        } elseif (!AiEngineerKnowledge::exists('brief')) {
            $business = 0;
            $businessDetail = 'missing';
            $businessDone = false;
        } else {
            $chars = mb_strlen(trim(AiEngineerKnowledge::text('brief')));
            $business = $chars >= 400 ? self::BUSINESS_MAX : 30;
            $businessDetail = $chars >= 400 ? 'provided' : 'short';
            $businessDone = $business >= self::BUSINESS_MAX;
        }

        if (!AiEngineerKnowledge::exists('systems')) {
            $systems = 0;
            $systemsDetail = 'missing';
        } else {
            $chars = mb_strlen(trim(AiEngineerKnowledge::text('systems')));
            $sections = AiEngineerKnowledge::sections(AiEngineerKnowledge::text('systems'));
            if ($sections >= 3) {
                $systems = self::SYSTEMS_MAX;
                $systemsDetail = sprintf('%d template sections covered', $sections);
            } elseif ($chars >= 300) {
                $systems = 22;
                $systemsDetail = sprintf('%d template section(s) covered', max(1, $sections));
            } else {
                $systems = 12;
                $systemsDetail = 'short';
            }
        }
        $systemsDone = $systems >= self::SYSTEMS_MAX;

        $notes = trim(AiEngineerKnowledge::text('agents')) !== '';
        $notesPoints = $notes ? self::NOTES_MAX : 0;

        $score = min(100, $business + $systems + $notesPoints);
        $missing = [];
        if (!$businessDone) {
            $missing[] = 'business brief';
        }
        if (!$systemsDone) {
            $missing[] = 'systems map';
        }
        if (!$notes) {
            $missing[] = 'engineer notes';
        }

        return [
            'score' => $score,
            'temperature' => self::temperature($score),
            'missing' => $missing,
            'parts' => [
                [
                    'key' => 'business',
                    'label' => 'Business brief',
                    'points' => $business,
                    'max' => self::BUSINESS_MAX,
                    'detail' => $businessDetail,
                    'done' => $businessDone,
                ],
                [
                    'key' => 'systems',
                    'label' => 'Systems map',
                    'points' => $systems,
                    'max' => self::SYSTEMS_MAX,
                    'detail' => $systemsDetail,
                    'done' => $systemsDone,
                ],
                [
                    'key' => 'notes',
                    'label' => 'Engineer notes',
                    'points' => $notesPoints,
                    'max' => self::NOTES_MAX,
                    'detail' => $notes ? 'present' : 'missing',
                    'done' => $notes,
                ],
            ],
        ];
    }

    /** cold | cool | warm | hot */
    public static function temperature(int $score): string
    {
        if ($score >= 90) {
            return 'hot';
        }
        if ($score >= 70) {
            return 'warm';
        }
        if ($score >= 40) {
            return 'cool';
        }
        return 'cold';
    }
}
