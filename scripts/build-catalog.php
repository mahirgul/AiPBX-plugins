<?php

declare(strict_types=1);

/**
 * php scripts/build-catalog.php [out-dir]: every community plugin as <slug>.zip (its folder, with
 * tests/docs/examples and bytecode caches left out) and catalog.json listing them with version and
 * SHA-256. CI publishes them on the release "catalog"; AiPBX 1.72+ installs from there when an
 * administrator turns the catalog on.
 */
function shouldExcludeFromPluginZip(string $rel): bool
{
    $norm = str_replace('\\', '/', $rel);
    if (preg_match('#^(?:tests|docs|examples)(?:/|$)#', $norm) === 1) {
        return true;
    }
    foreach (explode('/', $norm) as $segment) {
        if ($segment === '__pycache__'
            || $segment === '.pytest_cache'
            || $segment === '.mypy_cache'
            || $segment === '.ruff_cache'
            || $segment === '.DS_Store'
            || str_starts_with($segment, '.git')
        ) {
            return true;
        }
    }
    return preg_match('/\.(?:pyc|pyo|swp)$/i', $norm) === 1 || str_ends_with($norm, '~');
}

$root = dirname(__DIR__);
$out = $argv[1] ?? $root . '/dist';
if (!is_dir($out) && !mkdir($out, 0755, true) && !is_dir($out)) {
    throw new RuntimeException("Cannot create output directory {$out}");
}
$sharedDirReal = realpath($root . '/plugins/shared');
$keys = ['slug', 'name', 'name_i18n', 'description', 'description_i18n', 'version', 'author', 'author_url', 'category', 'icon', 'requires_aipbx'];
$plugins = [];
foreach (glob($root . '/plugins/community/*/plugin.json') ?: [] as $manifestPath) {
    $dir = dirname($manifestPath);
    $rawManifest = file_get_contents($manifestPath);
    if (!is_string($rawManifest)) {
        throw new RuntimeException("Cannot read {$manifestPath}");
    }
    $m = json_decode($rawManifest, true, 512, JSON_THROW_ON_ERROR);
    $slug = (string) ($m['slug'] ?? '');
    if ($slug !== basename($dir) || !preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug)) {
        fwrite(STDERR, "skip {$dir}: slug must match the folder name\n");
        exit(1);
    }
    $zipPath = "{$out}/{$slug}.zip";
    @unlink($zipPath);
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Cannot create zip archive {$zipPath}");
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    $names = [];
    foreach ($files as $file) {
        $pathname = $file->getPathname();
        $rel = substr($pathname, strlen($dir) + 1);
        if ($file->isLink()) {
            $targetReal = realpath($pathname);
            $allowedShared = is_string($sharedDirReal)
                && is_string($targetReal)
                && str_starts_with($targetReal, $sharedDirReal . DIRECTORY_SEPARATOR)
                && is_file($targetReal)
                && filetype($targetReal) === 'file';
            if (!$allowedShared) {
                throw new RuntimeException("Refusing symlink inside plugin {$slug}: {$pathname}");
            }
            if (!shouldExcludeFromPluginZip($rel)) {
                $names[$rel] = $targetReal;
            }
            continue;
        }
        if ($file->isDir()) {
            continue;
        }
        if (!$file->isFile() || filetype($pathname) !== 'file') {
            throw new RuntimeException("Refusing non-regular file inside plugin {$slug}: {$pathname}");
        }
        if (!shouldExcludeFromPluginZip($rel)) {
            $names[$rel] = $pathname;
        }
    }
    ksort($names);
    foreach ($names as $rel => $path) {
        $name = "{$slug}/{$rel}";
        if (!$zip->addFile($path, $name)) {
            throw new RuntimeException("Cannot add {$path} to {$zipPath}");
        }
        if (!$zip->setMtimeName($name, 946684800)) { // Keep the content hash stable across clean checkouts.
            throw new RuntimeException("Cannot set mtime for {$name} in {$zipPath}");
        }
        $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
    }
    if (!$zip->close()) {
        throw new RuntimeException("Cannot finalize zip archive {$zipPath}");
    }
    $sha = hash_file('sha256', $zipPath);
    if (!is_string($sha) || $sha === '') {
        throw new RuntimeException("Cannot compute SHA-256 of {$zipPath}");
    }
    $size = filesize($zipPath);
    if ($size === false) {
        throw new RuntimeException("Cannot determine size of {$zipPath}");
    }
    $asset = $slug . '-' . $sha . '.zip';
    if (!copy($zipPath, "{$out}/{$asset}")) {
        throw new RuntimeException("Cannot save catalog asset {$asset}");
    }
    $plugins[] = array_intersect_key($m, array_flip($keys)) + ['sha256' => $sha, 'size' => $size, 'asset' => $asset];
    echo "{$slug} {$m['version']}\n";
}
// "generated" lets AiPBX refuse an older, once valid catalog offered again; "expires" bounds freshness.
$generated = time();
$channel = trim((string) getenv('CATALOG_CHANNEL'));
$payload = [
    'generated' => $generated,
    'expires'   => $generated + 86400 * 30,
];
if ($channel === 'stable' || $channel === 'next') {
    $payload['channel'] = $channel;
}
$payload['plugins'] = $plugins;
$json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents("{$out}/catalog.json", $json) === false) {
    throw new RuntimeException("Cannot write {$out}/catalog.json");
}

// catalog.json.sig: a detached Ed25519 signature of exactly these bytes. AiPBX (1.74+) holds the
// public key and installs nothing from a catalog without a valid one; the catalog in turn names
// the SHA-256 of every .zip. The key is the Actions secret CATALOG_SIGNING_KEY.
$key = base64_decode((string) getenv('CATALOG_SIGNING_KEY'), true);
if (is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    $signature = base64_encode(sodium_crypto_sign_detached($json, $key));
    if (file_put_contents("{$out}/catalog.json.sig", $signature . "\n") === false) {
        throw new RuntimeException("Cannot write {$out}/catalog.json.sig");
    }
    $signedJson = json_encode([
        'payload'   => base64_encode($json),
        'signature' => $signature,
    ], JSON_THROW_ON_ERROR);
    if (file_put_contents("{$out}/catalog.signed.json", $signedJson) === false) {
        throw new RuntimeException("Cannot write {$out}/catalog.signed.json");
    }
    $pubKeyB64 = base64_encode(sodium_crypto_sign_publickey_from_secretkey($key));
    sodium_memzero($key);
    echo "signed, public key {$pubKeyB64}\n";
} elseif (getenv('CATALOG_REQUIRE_SIGNATURE') === '1') {
    fwrite(STDERR, "CATALOG_SIGNING_KEY is missing or not an Ed25519 secret key: the catalog would be published unsigned\n");
    exit(1);
} else {
    @unlink("{$out}/catalog.json.sig");
    @unlink("{$out}/catalog.signed.json");
    echo "not signed (no CATALOG_SIGNING_KEY)\n";
}
