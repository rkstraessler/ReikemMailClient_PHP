<?php
declare(strict_types=1);

// Build with the actual RKMail client; never substitute an independent HTTP implementation.
// Usage: php integrations/wordpress/build-plugin.php [--version=X.Y.Z] [client-root]
const VERSION_HEADER = '/^([ \t\/*#@]*Version:[ \t]*)(\S+)(?=[ \t]*\r?$)/m';

$clientRoot = null;
$version = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--version=')) {
        $version = substr($argument, strlen('--version='));
        continue;
    }
    $clientRoot = $argument;
}
$clientRoot = realpath($clientRoot ?? dirname(__DIR__, 2));
$pluginRoot = __DIR__ . '/rkmail';
if ($clientRoot === false || !is_file($clientRoot . '/src/EmailAPIClient.php')) {
    fwrite(STDERR, "Usage: php integrations/wordpress/build-plugin.php [--version=X.Y.Z] [client-root]\n");
    exit(1);
}
$package = json_decode((string)file_get_contents($clientRoot . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
if (($package['name'] ?? '') !== 'reikem/mail-client') {
    throw new RuntimeException('The source directory does not contain the reikem/mail-client package.');
}
$source = (string)file_get_contents($clientRoot . '/src/EmailAPIClient.php');
if (!str_contains($source, 'MAX_FILTER_CONTEXT_CHARACTERS') || !str_contains($source, 'reply_to[')) {
    throw new RuntimeException('The client must support the AI filter context and Reply-To.');
}

$mainFile = (string)file_get_contents($pluginRoot . '/rkmail.php');
if (preg_match(VERSION_HEADER, $mainFile, $match) !== 1) {
    throw new RuntimeException('The plugin header in rkmail.php has no Version field.');
}
$version ??= $match[2];
if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/D', $version) !== 1) {
    throw new InvalidArgumentException('The plugin version must be a semantic version such as 1.2.3 or 1.2.3-beta.1.');
}
// Release builds stamp the tag version into the packaged header only; the source stays unchanged.
$stampedMainFile = (string)preg_replace(VERSION_HEADER, '${1}' . $version, $mainFile, 1);

$hashes = [];
foreach (['src/EmailAPIClient.php', 'src/DTO/EmailAttachment.php', 'composer.json'] as $file) {
    $target = $pluginRoot . '/client/' . $file;
    if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true) && !is_dir(dirname($target))) {
        throw new RuntimeException('Cannot create the bundled client directory.');
    }
    if (!copy($clientRoot . '/' . $file, $target)) {
        throw new RuntimeException('Cannot copy a client file into the plugin.');
    }
    $hashes[$file] = hash_file('sha256', $target);
}
file_put_contents($pluginRoot . '/client/manifest.json', json_encode(['package' => $package['name'], 'sha256' => $hashes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
if (!class_exists(ZipArchive::class)) {
    throw new RuntimeException('The PHP zip extension is required to build the installation package.');
}
$dist = __DIR__ . '/dist';
if (!is_dir($dist) && !mkdir($dist, 0775, true) && !is_dir($dist)) {
    throw new RuntimeException('Cannot create the output directory.');
}
foreach (glob($dist . '/rkmail-wordpress-*.zip') ?: [] as $previous) {
    if (!unlink($previous)) {
        throw new RuntimeException('Cannot remove a previous installation package.');
    }
}
$path = $dist . '/rkmail-wordpress-' . $version . '.zip';
$zip = new ZipArchive();
if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Cannot create the ZIP file.');
}
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pluginRoot, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (!$file->isFile() || $file->isLink()) {
        continue;
    }
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($pluginRoot) + 1));
    $added = $relative === 'rkmail.php'
        ? $zip->addFromString('rkmail/rkmail.php', $stampedMainFile)
        : $zip->addFile($file->getPathname(), 'rkmail/' . $relative);
    if (!$added) {
        throw new RuntimeException('Cannot add a file to the installation package.');
    }
}
if (!$zip->close()) {
    throw new RuntimeException('Cannot finalize the ZIP file.');
}
echo $path, "\n";
