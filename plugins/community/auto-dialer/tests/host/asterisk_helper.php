<?php
class AsteriskHelper {
    public static array $commands=[];
    public static array $channels=['success'=>true,'output'=>''];
    public static function execCLI(string $cmd, bool $tableOutput = false): array {
        self::$commands[]=$cmd;
        return $cmd === 'core show channels concise' ? self::$channels : ['success'=>true,'output'=>''];
    }
    public static function reloadDialplan(): array { return ['success'=>true]; }
}
