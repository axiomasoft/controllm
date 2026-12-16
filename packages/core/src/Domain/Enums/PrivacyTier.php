<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * Data-residency and privacy tiers governing localized inference and DPA admission gates.
 */
#[Api(since: '1.3')]
enum PrivacyTier: string
{
    case TIER_A_AIRGAP = 'TIER_A_AIRGAP';
    case TIER_B_RF_LOCALIZED = 'TIER_B_RF_LOCALIZED';
    case TIER_C_FOREIGN_ZDR_SCRUBBED = 'TIER_C_FOREIGN_ZDR_SCRUBBED';
}
