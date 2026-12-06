<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Support;

use PHPUnit\Framework\Attributes\After;

/**
 * Starts throw-away FTP servers (tests/Support/ftp-server.py) for a test. Tests are skipped when Python with pyftpdlib
 * (and pyOpenSSL for TLS) is not available; SWBI_TEST_FTP_PYTHON selects the interpreter.
 */
trait FtpTestServer
{
    /** @var list<resource> */
    private array $ftpServers = [];

    /**
     * @param 'plain'|'tls'|'nomlsd' $mode
     * @return int Port on 127.0.0.1.
     */
    protected function startFtpServer(string $mode, string $root): int
    {
        $python = getenv('SWBI_TEST_FTP_PYTHON') ?: 'python3';
        $modules = $mode === 'tls' ? 'import pyftpdlib, OpenSSL' : 'import pyftpdlib';
        exec(escapeshellarg($python) . ' -c ' . escapeshellarg($modules) . ' 2>/dev/null', $out, $code);
        if ($code !== 0) {
            self::markTestSkipped('Python with pyftpdlib' . ($mode === 'tls' ? ' and pyOpenSSL' : '') . ' is not available (SWBI_TEST_FTP_PYTHON).');
        }
        $command = [$python, '-u', __DIR__ . '/ftp-server.py', $mode, $root];
        if ($mode === 'tls') {
            [$cert, $key] = $this->selfSignedCertificate(dirname($root));
            array_push($command, $cert, $key);
        }
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);
        $this->ftpServers[] = $process;
        $line = (string) fgets($pipes[1]);
        self::assertSame(1, preg_match('/^port (\d+)/', $line, $match), 'FTP test server did not start: ' . $line);

        return (int) $match[1];
    }

    /**
     * @return array{string, string} Certificate and key file for CN=localhost.
     */
    private function selfSignedCertificate(string $directory): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $key, 2);
        self::assertNotFalse($certificate);
        openssl_x509_export($certificate, $certPem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($directory . '/cert.pem', $certPem);
        file_put_contents($directory . '/key.pem', $keyPem);

        return [$directory . '/cert.pem', $directory . '/key.pem'];
    }

    #[After]
    protected function stopFtpServers(): void
    {
        foreach ($this->ftpServers as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->ftpServers = [];
    }
}
