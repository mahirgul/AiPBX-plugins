<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/GoogleWorkspaceClient.php';
require_once dirname(__DIR__) . '/lib/GoogleWorkspaceContacts.php';

return [
    'hooks' => [
        'googleFetchContacts' => static function (array $payload): array {
            $cfg = is_array($payload['config'] ?? null) ? $payload['config'] : [];
            $max = max(1, min(50000, (int) ($payload['max'] ?? 20000)));
            $preview = !empty($payload['preview']);
            $tokenUrl = array_key_exists('token_url', $payload) && is_string($payload['token_url']) ? $payload['token_url'] : null;
            $peopleUrl = array_key_exists('people_url', $payload) && is_string($payload['people_url']) ? $payload['people_url'] : null;
            try {
                return [
                    'ok'   => true,
                    'rows' => GoogleWorkspaceContacts::fetchLocal($cfg, $max, $preview, null, $tokenUrl, $peopleUrl),
                ];
            } catch (\Throwable $e) {
                return [
                    'ok'    => false,
                    'error' => $e->getMessage(),
                ];
            }
        },
        'googleCheckBusy' => static function (array $payload): array {
            $cfg = is_array($payload['config'] ?? null) ? $payload['config'] : [];
            $emails = is_array($payload['emails'] ?? null) ? array_values(array_filter($payload['emails'], 'is_string')) : [];
            $now = isset($payload['now']) && is_int($payload['now']) ? $payload['now'] : time();
            $tokenUrl = array_key_exists('token_url', $payload) && is_string($payload['token_url']) ? $payload['token_url'] : null;
            $freeBusyUrl = array_key_exists('freebusy_url', $payload) && is_string($payload['freebusy_url']) ? $payload['freebusy_url'] : null;
            try {
                return [
                    'ok'        => true,
                    'calendars' => GoogleWorkspaceClient::fetchFreeBusyLocal($cfg, $emails, $now, null, $tokenUrl, $freeBusyUrl),
                ];
            } catch (\Throwable $e) {
                return [
                    'ok'    => false,
                    'error' => $e->getMessage(),
                ];
            }
        },
    ],
];
