<?php

declare(strict_types=1);

namespace ControLlm\Panels;

use ControLlm\Contracts\Authorization\Authorizer;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Panels\Contracts\Registry\PanelProvider;
use Packman\Panels\Data\Admission\PanelAccess;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelDescriptor;
use Packman\Panels\Data\Panel\PanelReference;

/**
 * Headless Packman panel provider descriptor and fail-closed authorization bridge for ControLlm governance panels.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ControLlmPanelProvider implements PanelProvider
{
    /** @var array<string, string> */
    private const array ACTION_PERMISSIONS = [
        'view' => 'controllm.panel.view',
        'manage' => 'controllm.panel.manage',
        'execute' => 'controllm.panel.execute',
    ];

    public function __construct(
        private ?Authorizer $authorizer = null,
    ) {}

    #[Override]
    public function descriptor(): PanelDescriptor
    {
        return new PanelDescriptor(
            version: 'panel/1',
            key: 'controllm',
            owningModule: 'axiomasoft/controllm-core',
            requiredCapability: null,
            supportedActions: array_keys(self::ACTION_PERMISSIONS),
            label: 'ControLlm Governance',
        );
    }

    #[Override]
    public function access(PanelContext $context, PanelReference $panel): PanelAccess
    {
        if ($context->actorKind === 'guest') {
            return PanelAccess::deny('unauthenticated_actor');
        }

        if ($this->authorizer === null) {
            return PanelAccess::deny('authorizer_unbound');
        }

        $permitted = [];

        foreach (self::ACTION_PERMISSIONS as $action => $ability) {
            if ($this->authorizer->allows(null, $ability)) {
                $permitted[] = $action;
            }
        }

        if (! in_array('view', $permitted, true)) {
            return PanelAccess::deny('authorization_denied');
        }

        return new PanelAccess(
            view: true,
            actions: $permitted,
            reason: null,
        );
    }
}
