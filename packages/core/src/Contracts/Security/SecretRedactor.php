<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Security;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SecretRedactor
{
    public function redactText(string $message): string;

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    public function redactContext(?array $values): ?array;
}
