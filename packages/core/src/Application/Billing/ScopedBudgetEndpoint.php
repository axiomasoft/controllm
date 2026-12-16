<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use ControLlm\Application\Providers\YandexAiStudioClient;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Enums\PrivacyTier;
use ControLlm\Errors\BudgetProblemException;
use GuzzleHttp\Psr7\Response;
use Packman\Attributes\Api;

/**
 * PSR-7 HTTP adapter for host-facing scoped budget settlement and localized completions.
 */
#[Api(since: '1.3')]
final readonly class ScopedBudgetEndpoint
{
    public function __construct(
        private ScopedBudgetLedger $ledger,
    ) {}

    public function settle(string $reservationId, NormalizedUsage $usage, bool $partial = false): Response
    {
        return $this->respond(fn (): array => $this->ledger->settle($reservationId, $usage, $partial));
    }

    public function complete(
        YandexAiStudioClient $provider,
        string $reservationId,
        string $walletId,
        string $upperBoundMinor,
        string $prompt,
        int $maxTokens,
        PrivacyTier $tier = PrivacyTier::TIER_B_RF_LOCALIZED,
    ): Response {
        $service = new BudgetedCompletion($this->ledger, $provider);

        return $this->respond(fn (): array => $service->complete($reservationId, $walletId, $upperBoundMinor, $prompt, $maxTokens, $tier));
    }

    /** @param callable(): array<string, mixed> $action */
    private function respond(callable $action): Response
    {
        try {
            $receipt = $action();

            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                CanonicalJson::encode($receipt, unescapedLineTerminators: true),
            );
        } catch (BudgetProblemException $exception) {
            return new Response(
                $exception->getCode(),
                ['Content-Type' => 'application/problem+json'],
                CanonicalJson::encode($exception->problem()),
            );
        }
    }
}
