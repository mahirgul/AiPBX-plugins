<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/NumberParser.php';

return [
    'hooks' => [
        'parseNumbers' => static function (array $payload): array {
            $rawText = (string) ($payload['raw_text'] ?? '');
            return [
                'ok'   => true,
                'rows' => AutoDialerNumberParser::parseText($rawText),
            ];
        },
    ],
];
