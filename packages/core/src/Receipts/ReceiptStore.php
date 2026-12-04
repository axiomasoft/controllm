<?php

declare(strict_types=1);

namespace ControLLM\Receipts;

use Illuminate\Database\ConnectionInterface;
use LogicException;
use RuntimeException;

final readonly class ReceiptStore
{
    public function __construct(
        private string $directory,
        private ?ConnectionInterface $connection = null,
    ) {}

    /**
     * @return array{sha256: string, path: string}
     */
    public function store(string $effectKey, string $canonicalJson): array
    {
        if ($this->connection !== null) {
            if ($this->connection->transactionLevel() !== 0) {
                throw new LogicException('ReceiptStore requires Tx0 (outside database transactions).');
            }
            $pdo = method_exists($this->connection, 'getRawPdo') ? $this->connection->getRawPdo() : null;
            if ($pdo instanceof \PDO && $pdo->inTransaction()) {
                throw new LogicException('ReceiptStore requires Tx0 (PDO is inside a transaction).');
            }
        }

        $sha256 = hash('sha256', $canonicalJson);
        $safeKey = preg_replace('/[^a-zA-Z0-9._-]/', '_', $effectKey) ?: $sha256;
        $dir = rtrim($this->directory, '/');
        if ($dir !== '') {
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException(sprintf('Unable to create receipt directory "%s".', $dir));
            }
            $path = $dir.'/'.$safeKey.'-'.$sha256.'.json';
            $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $canonicalJson, LOCK_EX) === false || !rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException(sprintf('Unable to write receipt file "%s".', $path));
            }
        } else {
            $path = $safeKey.'-'.$sha256.'.json';
        }

        return [
            'sha256' => $sha256,
            'path' => $path,
        ];
    }
}
