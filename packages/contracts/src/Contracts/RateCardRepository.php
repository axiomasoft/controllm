<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Contracts;

use ControLLM\Contracts\Data\RateCardSnapshot;

interface RateCardRepository
{
    public function findActive(string $provider, string $model): ?RateCardSnapshot;

    public function findPinned(string $cardId, string $provider, string $model, string $digestSha256): ?RateCardSnapshot;
}
