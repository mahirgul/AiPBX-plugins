<?php

declare(strict_types=1);

/** The plugin page's words in English, Spanish, Turkish and German; any other portal language gets English. */
return static function (string $lang): array {
    $en = [
        'delivery' => 'Delivery',
        'title' => 'Zammad delivery',
        'test' => 'Test saved endpoint',
        'empty' => 'No calls sent yet.',
        'time' => 'Time',
        'event' => 'Event',
        'direction' => 'Direction',
        'from' => 'From',
        'to' => 'To',
        'result' => 'Result',
    ];
    $all = [
        'es' => [
            'delivery' => 'Entregas',
            'title' => 'Entregas a Zammad',
            'test' => 'Probar el endpoint guardado',
            'empty' => 'Aún no se ha enviado ninguna llamada.',
            'time' => 'Hora',
            'event' => 'Evento',
            'direction' => 'Sentido',
            'from' => 'De',
            'to' => 'Para',
            'result' => 'Resultado',
        ],
        'tr' => [
            'delivery' => 'Teslimat',
            'title' => 'Zammad teslimatı',
            'test' => 'Kayıtlı uç noktayı test et',
            'empty' => 'Henüz çağrı gönderilmedi.',
            'time' => 'Zaman',
            'event' => 'Olay',
            'direction' => 'Yön',
            'from' => 'Kimden',
            'to' => 'Kime',
            'result' => 'Sonuç',
        ],
        'de' => [
            'delivery' => 'Zustellung',
            'title' => 'Zustellung an Zammad',
            'test' => 'Gespeicherten Endpunkt testen',
            'empty' => 'Noch keine Anrufe gesendet.',
            'time' => 'Zeit',
            'event' => 'Ereignis',
            'direction' => 'Richtung',
            'from' => 'Von',
            'to' => 'An',
            'result' => 'Ergebnis',
        ],
    ];
    $code = strtolower(substr($lang, 0, 2));
    return ($all[$code] ?? []) + $en;
};
