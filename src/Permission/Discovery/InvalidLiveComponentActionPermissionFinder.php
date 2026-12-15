<?php

declare(strict_types=1);

namespace Odiseo\SyliusRbacPlugin\Permission\Discovery;

use Odiseo\SyliusRbacPlugin\Permission\Exception\InvalidPermissionSyntaxException;
use Odiseo\SyliusRbacPlugin\Permission\PermissionIdentifier;
use Odiseo\SyliusRbacPlugin\Permission\PermissionRegistryInterface;

/**
 * Finds `live_component_action_permissions` entries that name an unknown action on a known admin
 * live component, or reference a permission identifier the registry does not know about.
 *
 * Only declared entries are checked: omitting an action is valid and falls back to the component
 * mapping (or the built-in `sylius_admin:taxon:tree` rule).
 */
final readonly class InvalidLiveComponentActionPermissionFinder
{
    private const DEFAULT_ACTION = 'get';

    /**
     * @param array<string, list<string>> $liveComponentActions component name => `#[LiveAction]` method names
     * @param array<string, array<string, string>> $declaredActionPermissions component name => (action => permission identifier)
     */
    public function __construct(
        private array $liveComponentActions = [],
        private array $declaredActionPermissions = [],
    ) {
    }

    /**
     * @return list<array{component: string, action: string, permission: string, reason: string}>
     */
    public function find(PermissionRegistryInterface $registry): array
    {
        $issues = [];

        foreach ($this->declaredActionPermissions as $component => $actions) {
            $knownActions = $this->liveComponentActions[$component] ?? null;

            foreach ($actions as $action => $permission) {
                if (null !== $knownActions && self::DEFAULT_ACTION !== $action && !in_array($action, $knownActions, true)) {
                    $issues[] = [
                        'component' => $component,
                        'action' => $action,
                        'permission' => $permission,
                        'reason' => sprintf('action "%s" is not a #[LiveAction] on "%s"', $action, $component),
                    ];
                }

                try {
                    $identifier = PermissionIdentifier::fromString($permission);
                } catch (InvalidPermissionSyntaxException) {
                    $issues[] = [
                        'component' => $component,
                        'action' => $action,
                        'permission' => $permission,
                        'reason' => sprintf('permission "%s" is not a valid permission identifier', $permission),
                    ];

                    continue;
                }

                if (!$registry->has($identifier)) {
                    $issues[] = [
                        'component' => $component,
                        'action' => $action,
                        'permission' => $permission,
                        'reason' => sprintf('permission "%s" is not in the permission registry', $permission),
                    ];
                }
            }
        }

        return $issues;
    }
}
