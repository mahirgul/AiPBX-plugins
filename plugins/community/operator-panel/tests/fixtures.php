<?php
/**
 * Raw answers in the format Asterisk 22 prints them (as the core's own tests use), for the
 * parser tests and the local preview. Numbers and names are made up.
 */
$row = static function (string $chan, string $ctx, string $exten, string $state, string $app, string $data, string $cid, int $dur, string $bridge): string {
    return implode('!', [$chan, $ctx, $exten, '1', $state, $app, $data, $cid, '', '', '3', (string) $dur, $bridge, 'uid-' . substr(md5($chan), 0, 8)]);
};

$users = [
    ['100', 'Recepción', 0], ['101', 'Laura Méndez', 0], ['102', 'Pablo Rey', 0], ['103', 'Sala de juntas', 0],
    ['200', 'Ana Castro', 0], ['201', 'Javier Soto', 0], ['202', 'Marta Iglesias', 0], ['203', 'Diego Varela', 1],
    ['204', 'Lucía Fernández', 0], ['205', 'Hugo Pérez', 0], ['206', 'Elena Rivas', 0], ['207', 'Carlos Núñez', 0],
    ['300', 'Soporte 1', 0], ['301', 'Soporte 2', 0], ['302', 'Soporte 3', 0], ['303', 'Soporte 4', 0],
    ['304', 'Soporte 5', 0], ['305', 'Soporte 6', 0], ['400', 'Dirección', 1], ['401', 'Administración', 0],
    ['402', 'Contabilidad', 0], ['403', 'RR. HH.', 0], ['404', 'Almacén', 0],
];

$ep = static fn(string $name, string $state): string => sprintf(' Endpoint:  %-52s %-12s 0 of inf', $name . '/' . preg_replace('/-.*/', '', $name), $state);

return [
    'asterisk' => true,
    'users' => array_map(static fn($u) => ['extension' => $u[0], 'full_name' => $u[1], 'dnd_enabled' => $u[2]], $users),
    'queues_db' => [
        ['queue_name' => 'ventas', 'title' => 'Ventas'],
        ['queue_name' => 'soporte', 'title' => 'Soporte técnico'],
    ],
    'trunks_db' => [
        ['trunk_name' => 'operador_principal', 'title' => 'Operador principal', 'is_active' => 1],
        ['trunk_name' => 'operador_backup', 'title' => 'Operador respaldo', 'is_active' => 1],
        ['trunk_name' => 'moviles', 'title' => 'Pasarela móviles', 'is_active' => 0],
        ['trunk_name' => 'operador', 'title' => 'Operador (prefijo de otros)', 'is_active' => 1],
    ],
    'conferences_db' => [
        ['room_number' => '8000', 'title' => 'Comité semanal'],
        ['room_number' => '8001', 'title' => 'Clientes'],
    ],
    'endpoints' => [
        ' Endpoint:  <Endpoint/CID.....................................>  <State.....>  <Channels.>',
        $ep('100-sip', 'In use'), $ep('100-webrtc', 'Not in use'),
        $ep('101-sip', 'Ringing'), $ep('102-sip', 'Not in use'), $ep('103-sip', 'Unavailable'),
        $ep('200-sip', 'In use'), $ep('201-webrtc', 'In use'), $ep('202-sip', 'Not in use'),
        $ep('203-sip', 'Not in use'), $ep('204-sip', 'Not in use'), $ep('204-mob-webrtc', 'Not in use'),
        $ep('205-sip', 'In use'), $ep('206-sip', 'Unavailable'), $ep('207-webrtc', 'Not in use'),
        $ep('300-webrtc', 'In use'), $ep('301-webrtc', 'Not in use'), $ep('302-webrtc', 'In use'),
        $ep('303-webrtc', 'Ringing'), $ep('304-webrtc', 'Not in use'), $ep('305-webrtc', 'Unavailable'),
        $ep('400-sip', 'Not in use'), $ep('401-sip', 'In use'), $ep('402-sip', 'Not in use'),
        $ep('403-sip', 'Unavailable'), $ep('404-sip', 'Not in use'),
        $ep('operador_principal', 'Not in use'), $ep('operador_backup', 'Unavailable'), $ep('moviles', 'Unavailable'),
    ],
    'channels' => [
        // 100 answered an outside call (direct DID → reception)
        $row('PJSIP/operador_principal-00000101', 'from-trunk', '02079460000', 'Up', 'Dial', 'PJSIP/100-sip', '07700900123', 214, 'b1'),
        $row('PJSIP/100-sip-00000102', 'from-internal-pbx', '100', 'Up', 'AppDial', '(Outgoing Line)', '07700900123', 213, 'b1'),
        // 101 ringing: an internal call from 202
        $row('PJSIP/202-sip-00000103', 'from-internal', '101', 'Ring', 'Dial', 'PJSIP/101-sip', '202', 6, ''),
        $row('PJSIP/101-sip-00000104', 'from-internal-pbx', '101', 'Ringing', 'AppDial', '(Outgoing Line)', '202', 6, ''),
        // 200 called out to a customer
        $row('PJSIP/200-sip-00000105', 'from-internal', '01134960456', 'Up', 'Dial', 'PJSIP/01134960456@operador_principal', '200', 95, 'b2'),
        $row('PJSIP/operador_principal-00000106', 'from-trunk', '01134960456', 'Up', 'AppDial', '(Outgoing Line)', '01134960456', 94, 'b2'),
        // 201 and 205 internal call
        $row('PJSIP/201-webrtc-00000107', 'from-internal', '205', 'Up', 'Dial', 'PJSIP/205-sip', '201', 431, 'b3'),
        $row('PJSIP/205-sip-00000108', 'from-internal-pbx', '205', 'Up', 'AppDial', '(Outgoing Line)', '201', 430, 'b3'),
        // queue call to 300 through a Local pair
        $row('PJSIP/operador_principal-00000109', 'from-trunk', '02079460001', 'Up', 'Queue', 'soporte', '07700900766', 302, 'b4'),
        $row('Local/300@from-internal-pbx-0000000a;1', 'from-internal-pbx', '300', 'Up', 'AppQueue', '(Outgoing Line)', '07700900766', 251, 'b4'),
        $row('Local/300@from-internal-pbx-0000000a;2', 'from-internal-pbx', '300', 'Up', 'Dial', 'PJSIP/300-webrtc', '07700900766', 251, 'b5'),
        $row('PJSIP/300-webrtc-0000000b', 'from-internal-pbx', '300', 'Up', 'AppDial', '(Outgoing Line)', '07700900766', 250, 'b5'),
        // 302 in the voicemail menu
        $row('PJSIP/302-webrtc-0000000c', 'from-internal', '*97', 'Up', 'VoiceMailMain', '302@default', '302', 40, ''),
        // 303 ringing from the support queue
        $row('PJSIP/303-webrtc-0000000d', 'from-internal-pbx', '303', 'Ringing', 'AppDial', '(Outgoing Line)', '07700900322', 4, ''),
        // 401 in a conference
        $row('PJSIP/401-sip-0000000e', 'from-internal', '8000', 'Up', 'ConfBridge', '8000,,', '401', 812, ''),
        $row('PJSIP/402-sip-0000000f', 'from-internal', '8000', 'Up', 'ConfBridge', '8000,,', '402', 790, ''),
        // callers waiting in the support queue
        $row('PJSIP/operador_principal-00000110', 'from-trunk', '02079460001', 'Up', 'Queue', 'soporte', '07700900322', 48, ''),
        $row('PJSIP/operador_principal-00000111', 'from-trunk', '02079460001', 'Up', 'Queue', 'soporte', '07700900099', 95, ''),
        $row('PJSIP/operador_principal-00000112', 'from-trunk', '02079460002', 'Up', 'Queue', 'ventas', '07700900677', 12, ''),
        // parked call
        $row('PJSIP/operador_principal-00000113', 'from-trunk', '02079460000', 'Up', 'Park', 'default', '07700900344', 75, ''),
    ],
    'queue_show' => [
        "ventas has 1 calls (max unlimited) in 'rrmemory' strategy (18s holdtime, 154s talktime), W:0, C:37, A:2, SL:91.9%, SL2:94.6% within 30s",
        '   Members: ',
        '      Ana Castro (Local/200@from-internal-pbx/n from hint:200@from-internal-pbx) (ringinuse disabled) (In use) has taken 9 calls (last was 95 secs ago)',
        '      Javier Soto (Local/201@from-internal-pbx/n from hint:201@from-internal-pbx) (ringinuse disabled) (In use) has taken 7 calls (last was 431 secs ago)',
        '      Marta Iglesias (Local/202@from-internal-pbx/n from hint:202@from-internal-pbx) (ringinuse disabled) (paused:Comida was 640 secs ago) (Not in use) has taken 6 calls (last was 1200 secs ago)',
        '      Lucía Fernández (Local/204@from-internal-pbx/n from hint:204@from-internal-pbx) (ringinuse disabled) (dynamic) (Not in use) has taken 11 calls (last was 300 secs ago)',
        '   Callers: ',
        '      1. PJSIP/operador_principal-00000112 (wait:0:12, prio:0)',
        "soporte has 2 calls (max unlimited) in 'ringall' strategy (41s holdtime, 288s talktime), W:0, C:58, A:6, SL:79.3%, SL2:84.0% within 30s",
        '   Members: ',
        '      Soporte 1 (Local/300@from-internal-pbx/n from hint:300@from-internal-pbx) (ringinuse disabled) (In use) has taken 14 calls (last was 250 secs ago)',
        '      Soporte 2 (Local/301@from-internal-pbx/n from hint:301@from-internal-pbx) (ringinuse disabled) (paused:Formación was 900 secs ago) (Not in use) has taken 8 calls',
        '      Soporte 3 (Local/302@from-internal-pbx/n from hint:302@from-internal-pbx) (ringinuse disabled) (In use) has taken 12 calls',
        '      Soporte 4 (Local/303@from-internal-pbx/n from hint:303@from-internal-pbx) (ringinuse disabled) (Ringing) has taken 10 calls',
        '      Soporte 5 (Local/304@from-internal-pbx/n from hint:304@from-internal-pbx) (ringinuse disabled) (Not in use) has taken 9 calls',
        '      Soporte 6 (Local/305@from-internal-pbx/n from hint:305@from-internal-pbx) (ringinuse disabled) (Unavailable) has taken 0 calls',
        '      PJSIP/306-sip (ringinuse disabled) (dynamic) (Not in use) has taken no calls yet',
        '   Callers: ',
        '      1. PJSIP/operador_principal-00000111 (wait:1:35, prio:0)',
        '      2. PJSIP/operador_principal-00000110 (wait:0:48, prio:0)',
    ],
    'parking' => [
        'Parking Lot: default',
        '--------------------------------------------------------------------------',
        'Parking Extension           :  700',
        'Parking Space               :  701-720',
        '',
        'Parked Calls',
        '------------',
        '  Space               : 701',
        '  Channel             : PJSIP/operador_principal-00000113',
        '  Parker Dial String  : PJSIP/100-sip',
    ],
    'confbridge' => [
        'Conference Bridge Name           Users  Marked Locked Muted',
        '================================ ====== ====== ====== =====',
        '8000                                  2      0 No     No',
    ],
    'confbridge_rooms' => [
        '8000' => [
            'Channel                        Flags  User Profile     Bridge Profile   Menu             CallerID',
            '============================== ====== ================ ================ ================ ================',
            'PJSIP/401-sip-0000000e         A      default_user     default_bridge   default_menu     401',
            'PJSIP/402-sip-0000000f         m      default_user     default_bridge   default_menu     402',
        ],
    ],
];
