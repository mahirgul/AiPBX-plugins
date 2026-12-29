<?php

declare(strict_types=1);

/**
 * Verifies build-catalog.php archive hygiene, symlink embedding, and hash determinism:
 *  - Excludes tests/, docs/, examples/, __pycache__/, *.pyc/*.pyo, and .pytest_cache/
 *  - Embeds plugins/shared/* symlinks as regular files matching the shared source bytes
 *  - Produces byte-identical deterministic SHA-256 hashes across consecutive builds.
 */

$repoRoot = dirname(__DIR__, 2);
$buildScript = $repoRoot . '/scripts/build-catalog.php';
$sharedDir = realpath($repoRoot . '/plugins/shared');
if (!is_string($sharedDir)) {
    throw new RuntimeException('Missing plugins/shared directory');
}

$tmpOut1 = sys_get_temp_dir() . '/aipbx-cat-hygiene-1-' . bin2hex(random_bytes(6));
$tmpOut2 = sys_get_temp_dir() . '/aipbx-cat-hygiene-2-' . bin2hex(random_bytes(6));
$probePycacheDir = $repoRoot . '/plugins/community/wss-voice-bridge/service/__pycache__';
$createdProbeDir = !is_dir($probePycacheDir);
if ($createdProbeDir) {
    mkdir($probePycacheDir, 0755, true);
}
$probePyc = $probePycacheDir . '/hygiene_probe.cpython-312.pyc';
file_put_contents($probePyc, "compiled-probe-bytes");

$cleanupDir = static function (string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
};

try {
    foreach ([$tmpOut1, $tmpOut2] as $outDir) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($buildScript) . ' ' . escapeshellarg($outDir);
        exec($cmd, $lines, $code);
        if ($code !== 0) {
            throw new RuntimeException("build-catalog.php failed with exit code {$code}");
        }
    }

    $cat1 = json_decode((string) file_get_contents($tmpOut1 . '/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
    $cat2 = json_decode((string) file_get_contents($tmpOut2 . '/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
    $plugins1 = is_array($cat1['plugins'] ?? null) ? $cat1['plugins'] : [];
    $plugins2 = is_array($cat2['plugins'] ?? null) ? $cat2['plugins'] : [];
    if (count($plugins1) < 25 || count($plugins1) !== count($plugins2)) {
        throw new RuntimeException('Unexpected plugin count in catalog.json');
    }

    $shaBySlug2 = [];
    foreach ($plugins2 as $p2) {
        $shaBySlug2[(string) $p2['slug']] = (string) $p2['sha256'];
    }

    $checkedSymlinks = 0;
    foreach ($plugins1 as $entry) {
        $slug = (string) $entry['slug'];
        $sha = (string) $entry['sha256'];
        $asset = (string) $entry['asset'];

        if (($shaBySlug2[$slug] ?? '') !== $sha) {
            throw new RuntimeException("{$slug}: non-deterministic zip SHA-256 across consecutive builds");
        }
        $zipPath = $tmpOut1 . '/' . $asset;
        if (!is_file($zipPath) || hash_file('sha256', $zipPath) !== $sha) {
            throw new RuntimeException("{$slug}: asset SHA-256 mismatch");
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException("{$slug}: failed to open {$zipPath}");
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_starts_with($name, $slug . '/')) {
                throw new RuntimeException("{$slug}: unexpected entry prefix '{$name}'");
            }
            $rel = substr($name, strlen($slug) + 1);
            if (preg_match('#^(?:tests|docs|examples)(?:/|$)#', $rel) === 1
                || str_contains($rel, '__pycache__')
                || str_contains($rel, '.pytest_cache')
                || preg_match('/\.(?:pyc|pyo)$/i', $rel) === 1
            ) {
                throw new RuntimeException("{$slug}: excluded path leaked into zip archive: '{$name}'");
            }
        }

        // Verify every plugins/shared/* symlink inside this plugin matches the shared file byte-for-byte.
        $pluginDir = $repoRoot . '/plugins/community/' . $slug;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($pluginDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $file) {
            if (!$file->isLink()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($pluginDir) + 1));
            if (preg_match('#^(?:tests|docs|examples)(?:/|$)#', $rel) === 1) {
                continue;
            }
            $targetReal = realpath($file->getPathname());
            if (!is_string($targetReal) || !str_starts_with($targetReal, $sharedDir . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException("{$slug}: symlink {$rel} points outside plugins/shared");
            }
            $zipBytes = $zip->getFromName($slug . '/' . $rel);
            $sharedBytes = file_get_contents($targetReal);
            if ($zipBytes === false || $zipBytes !== $sharedBytes) {
                throw new RuntimeException("{$slug}: zip entry {$rel} does not match shared source {$targetReal}");
            }
            $checkedSymlinks++;
        }
        $zip->close();
    }

    echo "OK: catalog hygiene & determinism verified across " . count($plugins1) . " plugins ({$checkedSymlinks} shared symlinks checked)\n";
} finally {
    @unlink($probePyc);
    if ($createdProbeDir) {
        @rmdir($probePycacheDir);
    }
    $cleanupDir($tmpOut1);
    $cleanupDir($tmpOut2);
}
