<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Enums\PrivacyTier;
use ControLlm\Errors\BudgetProblemException;
use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use Packman\Attributes\Api;
use SensitiveParameter;
use Throwable;

/**
 * Localized Yandex AI Studio completion client gated on operator-approved 152-FZ DPA metadata.
 */
#[Api(since: '1.3')]
final readonly class YandexAiStudioClient
{
    private const string DEFAULT_ENDPOINT = 'https://ai.api.cloud.yandex.net/foundationModels/v1/completion';

    public function __construct(
        private ClientInterface $http,
        private string $folderId,
        #[SensitiveParameter] private string $apiKey,
        private ?string $dpaReference,
        private ?DateTimeImmutable $dpaValidUntil,
        private string $model = 'yandexgpt/latest',
        private string $endpoint = self::DEFAULT_ENDPOINT,
    ) {}

    public function requireAvailable(PrivacyTier $tier, ?DateTimeImmutable $now = null): void
    {
        $clock = $now ?? new DateTimeImmutable;

        if ($tier !== PrivacyTier::TIER_B_RF_LOCALIZED
            || trim($this->dpaReference ?? '') === ''
            || $this->dpaValidUntil === null
            || $this->dpaValidUntil <= $clock
            || trim($this->apiKey) === ''
            || preg_match('/^[a-z0-9-]+$/D', $this->folderId) !== 1) {
            throw new BudgetProblemException('PRIVACY_TIER_UNAVAILABLE', 503);
        }
    }

    /** @return array{text: string, usage: NormalizedUsage, partial: bool} */
    public function complete(
        string $prompt,
        int $maxTokens,
        PrivacyTier $tier = PrivacyTier::TIER_B_RF_LOCALIZED,
        ?DateTimeImmutable $now = null,
    ): array {
        $this->requireAvailable($tier, $now);

        try {
            $response = $this->http->request('POST', $this->endpoint, [
                'allow_redirects' => false,
                'timeout' => 60,
                'verify' => true,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Api-Key '.$this->apiKey,
                ],
                'body' => CanonicalJson::encode([
                    'modelUri' => 'gpt://'.$this->folderId.'/'.$this->model,
                    'completionOptions' => [
                        'stream' => false,
                        'maxTokens' => MeteringMath::positiveIntString((string) $maxTokens, 'maxTokens'),
                    ],
                    'messages' => [['role' => 'user', 'text' => $prompt]],
                ], unescapedLineTerminators: true),
            ]);

            if ($response->getStatusCode() === 200) {
                return $this->decode(json_decode((string) $response->getBody(), true, 32, JSON_THROW_ON_ERROR));
            }
        } catch (Throwable) {
            // Never propagate request bodies, provider diagnostics, or credentials.
        }

        throw new BudgetProblemException('PRIVACY_TIER_UNAVAILABLE', 503);
    }

    /** @return array{text: string, usage: NormalizedUsage, partial: bool} */
    private function decode(mixed $body): array
    {
        $result = is_array($body) ? ($body['result'] ?? null) : null;
        $alternative = is_array($result) && is_array($result['alternatives'] ?? null)
            ? ($result['alternatives'][0] ?? null)
            : null;
        $usage = is_array($result) ? ($result['usage'] ?? null) : null;

        if (! is_array($alternative)
            || ! is_array($alternative['message'] ?? null)
            || ! is_string($alternative['message']['text'] ?? null)
            || ! in_array($alternative['status'] ?? null, ['ALTERNATIVE_STATUS_FINAL', 'ALTERNATIVE_STATUS_TRUNCATED_FINAL'], true)
            || ! is_array($usage)
            || ! is_string($usage['inputTextTokens'] ?? null)
            || ! is_string($usage['completionTokens'] ?? null)) {
            throw new BudgetProblemException('PRIVACY_TIER_UNAVAILABLE', 503);
        }

        $modelSlug = explode('/', $this->model, 2)[0];

        return [
            'text' => $alternative['message']['text'],
            'partial' => $alternative['status'] === 'ALTERNATIVE_STATUS_TRUNCATED_FINAL',
            'usage' => new NormalizedUsage(
                provider: 'yandex',
                model: $modelSlug !== '' ? $modelSlug : 'yandexgpt',
                uncachedInputTokens: MeteringMath::toInt64Checked($usage['inputTextTokens']),
                outputTokens: MeteringMath::toInt64Checked($usage['completionTokens']),
            ),
        ];
    }
}
