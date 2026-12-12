<?php

declare(strict_types=1);

namespace Odiseo\SyliusRbacPlugin\Permission;

/**
 * Answers "what permission does invoking this live component action need?".
 *
 * `sylius_admin_live_component` is one route shared by every live component in the admin, so no
 * single permission means the right thing for all of it. Exact action overrides win first, then
 * the built-in `sylius_admin:taxon:tree` rule, then the component-wide mapping.
 *
 * `sylius_admin:taxon:tree` has its own built-in rule because its default action only renders the
 * tree, while `moveUp`/`moveDown` reorder it for real (`TreeComponent::moveUp()` calls
 * `$manager->flush()` directly, with no permission check of its own). Splitting it in two lets a
 * read-only role browse the tree without also being able to reorder it.
 */
final readonly class LiveComponentPermissionResolver implements LiveComponentPermissionResolverInterface
{
    private const DEFAULT_ACTION = 'get';

    /**
     * @param array<string, string> $componentPermissions component name => permission identifier
     * @param array<string, array<string, string>> $componentActionPermissions component name => (exact action name => permission identifier)
     */
    public function __construct(
        private array $componentPermissions = [],
        private array $componentActionPermissions = [],
    ) {
    }

    public function resolve(string $component, string $action): ?string
    {
        if (isset($this->componentActionPermissions[$component][$action])) {
            return $this->componentActionPermissions[$component][$action];
        }

        if (self::TAXON_TREE_COMPONENT === $component) {
            return self::DEFAULT_ACTION === $action ? 'sylius.taxon.index' : 'sylius.taxon.update';
        }

        return $this->componentPermissions[$component] ?? null;
    }
}
