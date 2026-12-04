<?php

use App\Releases\Secrets\SecretRules;

it('finds provider tokens and reports the line', function (string $secret, string $rule) {
    $findings = (new SecretRules)->scan('src/config.js', "const a = 1;\nconst key = '{$secret}';\n");

    expect($findings)->toHaveCount(1)
        ->and($findings[0]['rule'])->toBe($rule)
        ->and($findings[0]['line'])->toBe(2)
        ->and($findings[0]['match'])->not->toContain(substr($secret, 8));
})->with([
    'aws' => ['AKIA'.'QYLPMN5HHHFPZAM2', 'aws-access-token'],
    'github' => ['ghp_'.str_repeat('A1b2', 9), 'github-pat'],
    'stripe' => ['sk_live_'.str_repeat('a1B2', 6), 'stripe-access-token'],
    'slack' => ['xoxb-'.'1234567890-1234567890123-'.str_repeat('a', 24), 'slack-token'],
    'npm' => ['npm_'.str_repeat('a1B2', 9), 'npm-access-token'],
    'google' => ['AIza'.str_repeat('x', 35), 'gcp-api-key'],
    'fleetbase' => ['flbp_'.str_repeat('a', 40), 'fleetbase-registry-token'],
    'anthropic' => ['sk-ant-api03-'.str_repeat('a', 90), 'anthropic-api-key'],
]);

it('finds private keys and AWS secrets in assignments', function () {
    $rules = new SecretRules;
    $pem = "-----BEGIN RSA PRIVATE KEY-----\n".str_repeat('MIIEowIBAAKCAQEA', 6)."\n-----END RSA PRIVATE KEY-----";

    expect($rules->scan('key.pem', $pem)[0]['rule'])->toBe('private-key')
        ->and($rules->scan('config.php', "'aws_secret_access_key' => '".str_repeat('aB3/', 10)."',")[0]['rule'])->toBe('aws-secret-access-key')
        // Code that only mentions the header is not a key.
        ->and($rules->scan('parser.js', "if (pem.startsWith('-----BEGIN RSA PRIVATE KEY-----')) {}"))->toBe([]);
});

it('finds a private key in every form it is written in', function (string $text, int $count) {
    $findings = (new SecretRules)->scan('file', $text);

    expect($findings)->toHaveCount($count)
        ->and(array_unique(array_column($findings, 'rule')))->toBe(['private-key']);
})->with(function () {
    $line = str_repeat('MIIEowIBAAKCAQEA', 4);

    return [
        'one 64 character line (Ed25519)' => ["-----BEGIN PRIVATE KEY-----\n{$line}\n-----END PRIVATE KEY-----", 1],
        'CRLF line ends' => ["-----BEGIN EC PRIVATE KEY-----\r\n{$line}\r\n{$line}\r\n-----END EC PRIVATE KEY-----", 1],
        'newlines escaped in JSON' => ['{"private_key": "-----BEGIN PRIVATE KEY-----\n'.$line.'\n'.$line.'\n-----END PRIVATE KEY-----\n"}', 1],
        'OpenSSH' => ["-----BEGIN OPENSSH PRIVATE KEY-----\n".str_repeat("b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW\n", 5).'-----END OPENSSH PRIVATE KEY-----', 1],
        'encrypted PEM with its headers' => ["-----BEGIN RSA PRIVATE KEY-----\nProc-Type: 4,ENCRYPTED\nDEK-Info: AES-256-CBC,0123456789ABCDEF\n\n{$line}\n{$line}\n-----END RSA PRIVATE KEY-----", 1],
        'PGP block' => ["-----BEGIN PGP PRIVATE KEY BLOCK-----\nVersion: GnuPG v2\n\n{$line}\n{$line}\n=AbCd\n-----END PGP PRIVATE KEY BLOCK-----", 1],
        'joined strings in code' => ['var k = "-----BEGIN PRIVATE KEY-----\n" +'."\n".'  "'.$line.'\n" +'."\n".'  "-----END PRIVATE KEY-----";', 1],
        'two keys' => ["-----BEGIN PRIVATE KEY-----\n{$line}\n-----END PRIVATE KEY-----\n-----BEGIN PRIVATE KEY-----\n{$line}\n-----END PRIVATE KEY-----", 2],
    ];
});

it('does not take text that only names a private key header for a key', function (string $text) {
    expect((new SecretRules)->scan('assets/engine-vendor.js', $text))->toBe([]);
})->with(function () {
    $line = str_repeat('MIIEowIBAAKCAQEA', 4);
    $words = str_repeat('some words ', 30);

    return [
        // The form placeholder of a field that takes a .p8 key, once per language in a bundle.
        'placeholders in a translations bundle' => [str_repeat('"p8-placeholder":"-----BEGIN PRIVATE KEY-----","other":"'.$words.'",', 4)],
        'a placeholder, then a public key' => ['"p8-placeholder":"-----BEGIN PRIVATE KEY-----","other":"'.$words."\";\n-----BEGIN PUBLIC KEY-----\n{$line}\n-----END PUBLIC KEY-----"],
        'code that wraps a key in its markers' => ['return "-----BEGIN PRIVATE KEY-----\n" + body.match(/.{1,64}/g).join("\n") + "\n-----END PRIVATE KEY-----";'],
        'code that strips the markers' => ['pem.replace("-----BEGIN PRIVATE KEY-----", "").replace(/\s+/g, "").split("").filter(Boolean).join("").replace("-----END PRIVATE KEY-----", "")'],
        'documentation with the key left out' => ["-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----"],
    ];
});

it('scans a multi-megabyte bundle to its end', function () {
    // A minified bundle is a few very long lines. A pattern that runs out of steps on one
    // makes preg return false, which would read as "nothing found".
    $filler = str_repeat('function a(b,c){return b-c?d.e(f,"g-h"):i[j]||{k:1,l:"m n o"}}', 4000);
    $bundle = str_repeat('"p8-placeholder":"-----BEGIN PRIVATE KEY-----",'.$filler, 12);
    $line = str_repeat('MIIEowIBAAKCAQEA', 4);
    $key = 'var k="-----BEGIN PRIVATE KEY-----\n'.$line.'\n'.$line.'\n-----END PRIVATE KEY-----";';

    expect(strlen($bundle))->toBeGreaterThan(2_000_000)
        ->and((new SecretRules)->scan('assets/engine-vendor.js', $bundle))->toBe([])
        ->and(preg_last_error())->toBe(PREG_NO_ERROR);

    $findings = (new SecretRules)->scan('assets/engine-vendor.js', $bundle.$key);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]['rule'])->toBe('private-key')
        ->and($findings[0]['match'])->toStartWith('-----B');
});

it('honours gitleaks:allow and ignores binary files', function () {
    $rules = new SecretRules;
    $token = 'ghp_'.str_repeat('A1b2', 9);

    expect($rules->scan('a.js', "const t = '{$token}'; // gitleaks:allow"))->toBe([])
        ->and($rules->scan('a.png', "\x89PNG\0\0{$token}"))->toBe([]);
});

it('flags files that hold credentials by convention', function () {
    $rules = new SecretRules;

    expect($rules->scan('.env', 'APP_KEY=x')[0]['description'])->toBe('Environment file (.env)')
        ->and($rules->scan('config/.env.production', '')[0]['rule'])->toBe('sensitive-file')
        ->and($rules->scan('.env.example', 'APP_KEY='))->toBe([])
        ->and($rules->scan('deploy/id_rsa', null)[0]['description'])->toBe('SSH private key (id_rsa)')
        ->and($rules->scan('certs/server.p12', null))->toHaveCount(1)
        ->and($rules->scan('.npmrc', '//registry.npmjs.org/:_authToken=abc123'))->toHaveCount(1)
        ->and($rules->scan('.npmrc', '//registry.npmjs.org/:_authToken=${NPM_TOKEN}'))->toBe([])
        ->and($rules->scan('auth.json', '{"bearer": {"registry.fleetbase.io": "flbp_x"}}'))->toHaveCount(1)
        ->and($rules->scan('auth.json', '{"bearer": {}}'))->toBe([]);
});

it('redacts matches', function () {
    expect(SecretRules::redact('AKIAQYLPMN5HHHFPZAM2'))->toBe('AKIAQ…[20 chars]')
        ->and(SecretRules::redact('abc'))->toBe('…[3 chars]');
});
