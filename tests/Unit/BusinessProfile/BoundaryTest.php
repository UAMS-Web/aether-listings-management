<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/**
 * The sync's classes stay off the framework and the network, and no credential
 * or account group identifier is committed.
 *
 * @command  vendor/bin/pest tests/Unit/BusinessProfile/BoundaryTest.php
 */
/**
 * The forbidden names a source file uses: a class under a framework or HTTP
 * namespace, or a call to a network, filesystem or framework function.
 *
 * Read from the file's own tokens, so comments and strings do not count. Pest's
 * `toUse()` finds the same names, but loads every class of each namespace to do it.
 *
 * @param  string  $file  The PHP file to read.
 * @return list<string> The forbidden names used, in the order met.
 */
function forbiddenNames(string $file): array
{
    $namespaces = ['Illuminate\\', 'Statamic\\', 'GuzzleHttp\\', 'Symfony\\Component\\HttpClient\\'];
    $functions = [
        'curl_init', 'curl_exec', 'file_get_contents', 'fopen', 'fsockopen', 'stream_socket_client',
        'stream_context_create', 'socket_create', 'get_headers', 'env', 'config', 'app',
    ];

    $tokens = array_values(array_filter(
        PhpToken::tokenize((string) file_get_contents($file)),
        fn (PhpToken $token): bool => ! $token->isIgnorable(),
    ));

    $found = [];

    foreach ($tokens as $index => $token) {
        if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            continue;
        }

        $name = ltrim($token->text, '\\');

        // A method, a declaration or a class that shares a function's name is not the function
        $previous = $tokens[$index - 1] ?? null;
        $isCall = ($tokens[$index + 1] ?? null)?->text === '('
            && $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW]) !== true;

        if (array_any($namespaces, fn (string $namespace): bool => str_starts_with($name.'\\', $namespace))
            || ($isCall && in_array(strtolower($name), $functions, true))) {
            $found[] = $name;
        }
    }

    return $found;
}

it('keeps the Business Profile classes off the framework and the network, outside the injected transport', function (): void {
    $directory = new RecursiveDirectoryIterator(__DIR__.'/../../../src/BusinessProfile', FilesystemIterator::SKIP_DOTS);
    $found = [];
    $read = 0;

    foreach (new RecursiveIteratorIterator($directory) as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $read++;

        foreach (forbiddenNames($file->getPathname()) as $name) {
            $found[] = $file->getFilename().': '.$name;
        }
    }

    expect($read)->toBeGreaterThan(10)
        ->and($found)->toBe([]);
});

// Controls for the check above: it sees each kind of forbidden name where one is used
it('sees each kind of forbidden name in a source file', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'boundary');

    if ($file === false) {
        throw new RuntimeException('No temporary file could be made.');
    }

    file_put_contents($file, <<<'PHP'
        <?php
        use Illuminate\Support\Str;
        use Statamic\Facades\{Entry};
        use GuzzleHttp;
        new \Symfony\Component\HttpClient\CurlHttpClient();
        \curl_init();
        file_get_contents('x');
        $client->config('not the helper'); // env('not a call')
        PHP);

    expect(forbiddenNames($file))->toBe([
        Str::class,
        'Statamic\Facades',
        'GuzzleHttp',
        'Symfony\Component\HttpClient\CurlHttpClient',
        'curl_init',
        'file_get_contents',
    ]);

    unlink($file);
});

it('commits no account group identifier or credential value in the source or the configuration', function (): void {
    // Read every committed PHP file the add-on ships
    $files = array_merge(glob(__DIR__.'/../../../src/BusinessProfile/*.php') ?: [], [__DIR__.'/../../../config/aether-listings-management.php']);
    expect(count($files))->toBeGreaterThan(10);

    $found = [];
    foreach ($files as $file) {
        $contents = (string) file_get_contents($file);

        // An account group ID, an OAuth client ID, a client secret or a refresh token
        if (preg_match('#accounts/\d{6,}|\d{6,}-[a-z0-9]+\.apps\.googleusercontent\.com|GOCSPX-|1//0[0-9A-Za-z_-]{20,}#', $contents) === 1) {
            $found[] = basename($file);
        }
    }

    expect($found)->toBe([]);
});

it('detects an account group identifier, a client ID, a secret and a refresh token when one is present', function (string $value): void {
    // The same pattern as above, against a value of each kind
    expect(preg_match('#accounts/\d{6,}|\d{6,}-[a-z0-9]+\.apps\.googleusercontent\.com|GOCSPX-|1//0[0-9A-Za-z_-]{20,}#', $value))->toBe(1);
})->with([
    'account group' => ["'provider' => 'accounts/112233445566'"],
    'client ID' => ['123456789012-abcdefg.apps.googleusercontent.com'],
    'client secret' => ['GOCSPX-abc'],
    'refresh token' => ['1//0abcdefghijklmnopqrstuvwxyz'],
]);

it('ships no silo, no mode and credentials read only from the environment', function (): void {
    /** @var array{credentials: array<string, string>, silos: array<string, mixed>, modes: array<string, string>, production_host: string} $config */
    $config = require __DIR__.'/../../../config/aether-listings-management.php';
    $source = (string) file_get_contents(__DIR__.'/../../../config/aether-listings-management.php');

    expect($config['silos'])->toBe([])
        ->and($config['modes'])->toBe([])
        ->and($source)->toContain("env('GOOGLE_BUSINESS_PROFILE_CLIENT_ID', '')")
        ->and($source)->toContain("env('GOOGLE_BUSINESS_PROFILE_CLIENT_SECRET', '')")
        ->and($source)->toContain("env('GOOGLE_BUSINESS_PROFILE_REFRESH_TOKEN', '')")
        ->and($source)->toContain("env('BUSINESS_PROFILE_PRODUCTION_HOST', '')")
        ->and($source)->toContain("env('BUSINESS_PROFILE_PRODUCTION_MARKER', '')");
});
