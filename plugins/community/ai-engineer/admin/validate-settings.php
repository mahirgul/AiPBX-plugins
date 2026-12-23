<?php
declare(strict_types=1);

/**
 * Validate the plugin settings before they are saved.
 * Throws RuntimeException with an honest message on a bad value.
 *
 * @param array<string, mixed> $settings
 */
return static function (array $settings): void {
    foreach (['name' => 'On-duty engineer name', 'relief_name' => 'Relief engineer name'] as $key => $label) {
        $value = trim((string) ($settings[$key] ?? ''));
        if ($value === '' || !preg_match('/^[\p{L}\p{N} .\'_-]{1,30}$/u', $value)) {
            throw new \RuntimeException($label . ' must be 1 to 30 letters, numbers, spaces, dots, dashes or underscores.');
        }
    }
    foreach (['model_source' => 'On-duty model source', 'relief_model_source' => 'Relief model source'] as $key => $label) {
        $value = trim((string) ($settings[$key] ?? 'system'));
        if (!preg_match('/^(system|cloud:[a-z0-9_]{2,32})$/', $value)) {
            throw new \RuntimeException($label . ' must be "system" or a Cloud AI account id such as "cloud:openai".');
        }
    }
    foreach (['relief_hours' => 'Relief hours', 'quiet_hours' => 'Quiet hours'] as $key => $label) {
        $value = trim((string) ($settings[$key] ?? ''));
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $value)) {
            throw new \RuntimeException($label . ' must be HH:MM-HH:MM (the window may cross midnight).');
        }
    }
    $mode = trim((string) ($settings['opencode_mode'] ?? 'disabled'));
    if ($mode !== '' && !in_array($mode, ['disabled', 'approval', 'automatic'], true)) {
        throw new \RuntimeException('Opencode mode must be disabled, approval or automatic.');
    }
    foreach (['opencode_model' => 'On-duty opencode model', 'relief_opencode_model' => 'Relief opencode model'] as $key => $label) {
        $value = trim((string) ($settings[$key] ?? ''));
        if ($value !== '' && !preg_match('/^[a-z0-9][a-z0-9._-]{0,31}\/[A-Za-z0-9][A-Za-z0-9._\/:-]{0,120}(#[A-Za-z0-9._-]{1,24})?$/', $value)) {
            throw new \RuntimeException($label . ' must be provider/model, for example openai/gpt-5.4-mini, xai/grok-4.5 or opencode/big-pickle.');
        }
    }
};
