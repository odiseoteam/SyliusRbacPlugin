<?php

declare(strict_types=1);

namespace Odiseo\SyliusRbacPlugin\DependencyInjection;

use Odiseo\SyliusRbacPlugin\Compatibility\SyliusVersion;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    /**
     * Hookables under an "actions" hook that deliberately carry no permission: form controls
     * (`update`, `cancel`...), navigation (`list`, `show`, `view_in_store`), and the catalog
     * promotion's discount rows, which aren't action buttons despite the hook name. Listed so a
     * new one from Sylius fails the build instead of going unnoticed.
     *
     * @var array<string, list<string>>
     */
    private const UNGATED_ACTION_HOOKABLES = [
        'sylius_admin.common.create.content.header.title_block.actions' => ['cancel', 'create'],
        'sylius_admin.common.update.content.header.title_block.actions' => ['cancel', 'update', 'show'],
        'sylius_admin.product.update.content.header.title_block.actions' => ['cancel', 'update', 'view_in_store'],
        'sylius_admin.product.show.content.header.title_block.actions' => ['view_in_store'],
        'sylius_admin.product_variant.update.content.header.title_block.actions' => ['cancel', 'update', 'view_in_store'],
        'sylius_admin.product.generate_variants.content.header.title_block.actions' => ['cancel', 'generate'],
        'sylius_admin.promotion_coupon.generate.content.header.title_block.actions' => ['cancel', 'generate'],
        'sylius_admin.order.history.content.header.title_block.actions' => ['back'],
        'sylius_admin.catalog_promotion.show.content.sections.actions' => ['action'],
        'sylius_admin.catalog_promotion.show.content.sections.actions.action#percentage_discount' => ['type', 'amount'],
        'sylius_admin.catalog_promotion.show.content.sections.actions.action#fixed_discount' => ['type', 'channels_amount'],
    ];

    /**
     * Ungated hookables that only exist from Sylius 2.1 on: `order/index.yaml` -- the order
     * grid's own cancel button -- does not ship before 2.1, and before then the order screen's
     * `.actions` hook has no `back`/`list`, there being no Actions dropdown yet. A `private
     * const` can't express that, since it has to be a compile-time literal;
     * `ungatedActionHookables()` is where the two merge.
     *
     * @var array<string, list<string>>
     */
    private const UNGATED_ACTION_HOOKABLES_SYLIUS_2_1 = [
        'sylius_admin.order.index.content.header.title_block.actions' => ['cancel'],
        'sylius_admin.order.show.content.header.title_block.actions' => ['back', 'list'],
    ];

    /** @return array<string, list<string>> */
    private static function ungatedActionHookables(): array
    {
        if (!SyliusVersion::isAtLeast('2.1.0')) {
            return self::UNGATED_ACTION_HOOKABLES;
        }

        return [...self::UNGATED_ACTION_HOOKABLES, ...self::UNGATED_ACTION_HOOKABLES_SYLIUS_2_1];
    }

    /**
     * Live components that deliberately require no permission -- the counterpart to
     * `excluded_routes`, for the fourth kind of route (see `AdminRouteAuthorizationListener`).
     *
     * `channel_selector` only changes which channel the *other* dashboard widgets are filtered
     * by; it exposes nothing and mutates nothing on its own, so nothing needs to be granted to
     * use it once the dashboard itself is reachable.
     *
     * @var list<string>
     */
    private const LIVE_COMPONENT_EXCLUDED = [
        'sylius_admin:dashboard:channel_selector',
    ];

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('odiseo_sylius_rbac');

        /** @var ArrayNodeDefinition $rootNode */
        $rootNode = $treeBuilder->getRootNode();
        $rootNode->addDefaultsIfNotSet();

        $rootNode
            ->children()
                ->arrayNode('route_permissions')
                    ->info('Maps admin routes to the permission they require. Ships with the routes Sylius leaves uncovered; applications and plugins add their own.')
                    ->useAttributeAsKey('route')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('permission')
                                ->isRequired()
                                ->cannotBeEmpty()
                                ->info('Permission identifier, "{package}.{subject}.{operation}".')
                            ->end()
                            ->scalarNode('label')->defaultNull()->end()
                            ->scalarNode('group')->defaultNull()->end()
                            ->arrayNode('package')
                                ->info('Composer package the route needs to exist, for a route only some installations have. The declaration is dropped unless every package listed is installed, so it neither covers a route that is not there nor reports itself orphaned. A route that one plugin only registers when a second one is present needs both. Leave unset for a route that is always there.')
                                ->beforeNormalization()->castToArray()->end()
                                ->scalarPrototype()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('declared_permissions')
                    ->info('Standalone permissions declared without a route, keyed by permission identifier "{package}.{subject}.{operation}", with optional label and group.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('permission')
                    ->arrayPrototype()
                        ->validate()
                            ->ifTrue(static fn (array $metadata): bool => (isset($metadata['label']) && !is_string($metadata['label'])) || (isset($metadata['group']) && !is_string($metadata['group'])))
                            ->thenInvalid('The label and group of a standalone permission must be strings or null.')
                        ->end()
                        ->children()
                            ->scalarNode('label')->defaultNull()->end()
                            ->scalarNode('group')->defaultNull()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('sylius_sections')
                    ->info('Pre-v3 map of section name to admin route name prefixes. Read only by odiseo:rbac:migrate-permissions. Defaults come from config/app/legacy_sections.yaml and merge with what the app declares. Removed in 4.0.')
                    ->useAttributeAsKey('section')
                    ->arrayPrototype()->scalarPrototype()->end()->end()
                ->end()
                ->arrayNode('custom_sections')
                    ->info('Pre-v3 sections declared by the application or by third-party plugins, in the same shape as sylius_sections. Still accepted so an upgrading application boots with its old configuration in place, and so roles holding a custom section migrate to the routes it covered. Defaults come from config/app/legacy_sections.yaml and merge by key. Removed in 4.0.')
                    ->useAttributeAsKey('section')
                    ->arrayPrototype()->scalarPrototype()->end()->end()
                ->end()
                ->arrayNode('subject_parents')
                    ->info('Subjects that belong under another subject in the permission tree, for the cases the identifier cannot express or gets wrong. A subject whose identifier correctly extends its parent -- sylius.promotion_coupon under sylius.promotion -- is nested without being listed here. Defaults come from config/app/subject_parents.yaml, a real config source merged with whatever an app adds, not a schema default an app override would replace.')
                    ->useAttributeAsKey('subject')
                    ->scalarPrototype()->end()
                ->end()
                ->arrayNode('folded_api_subjects')
                    ->info('Resources with no admin screen of their own -- images, translations, provinces -- whose operations resolve to the parent\'s "update" or "show" instead of a permission of their own. Defaults come from config/app/folded_api_subjects.yaml, a real config source merged with whatever an app adds, not a schema default an app override would replace.')
                    ->useAttributeAsKey('subject')
                    ->scalarPrototype()->end()
                ->end()
                ->booleanNode('deny_unprotected_admin_routes')
                    ->info('Deny any admin route that no permission covers. On by default: a route nobody protected is the failure this plugin exists to prevent. Turn it off to let uncovered routes through while migrating an application that has many of them.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('excluded_routes')
                    ->info('Admin routes that deliberately require no permission, such as login and password reset. Listing them is what lets a coverage check tell "decided to leave open" apart from "forgot".')
                    ->scalarPrototype()->end()
                ->end()
                ->arrayNode('entity_autocomplete_permissions')
                    ->info('Entity-autocomplete aliases fixed to one entity, mapped to the permission its own index screen already checks. See EntityAutocompletePermissionResolver. Defaults come from config/app/entity_autocomplete_permissions.yaml, a real config source merged with whatever an app adds, not a schema default an app override would replace.')
                    ->useAttributeAsKey('alias')
                    ->scalarPrototype()->end()
                ->end()
                ->arrayNode('live_component_permissions')
                    ->info('Live components mapped to the permission their own screen already checks. See LiveComponentPermissionResolver. Defaults come from config/app/live_component_permissions.yaml, a real config source merged with whatever an app adds, not a schema default an app override would replace.')
                    ->useAttributeAsKey('component')
                    ->scalarPrototype()->end()
                ->end()
                ->arrayNode('live_component_action_permissions')
                    ->info('Live component actions mapped to the permission each action requires. Component name, then exact case-sensitive action name ("get" for the default Live action; "_batch" is reserved), then a non-empty permission identifier. See LiveComponentPermissionResolver.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('component')
                    ->arrayPrototype()
                        ->normalizeKeys(false)
                        ->useAttributeAsKey('action')
                        ->requiresAtLeastOneElement()
                        ->validate()
                            ->ifTrue(static fn (array $actions): bool => array_key_exists('_batch', $actions))
                            ->thenInvalid('Action "_batch" is reserved and cannot be configured under live_component_action_permissions.')
                        ->end()
                        ->scalarPrototype()
                            ->cannotBeEmpty()
                            ->validate()
                                ->ifTrue(static fn (mixed $permission): bool => !is_string($permission) || '' === $permission || $permission !== trim($permission))
                                ->thenInvalid('Live component action permission must be a non-empty string identifier without surrounding whitespace.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('hookable_permissions')
                    ->info('Hookables Sylius already registered, mapped to the permission that has to be granted for them to render. Hook name, then hookable name, then one permission or a list granting on any of them. See InjectHookablePermissionsPass.')
                    ->useAttributeAsKey('hook')
                    ->arrayPrototype()
                        ->useAttributeAsKey('hookable')
                        ->arrayPrototype()
                            ->beforeNormalization()->castToArray()->end()
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ungated_action_hookables')
                    ->info('Hookables under an "actions" hook that deliberately carry no permission. Listing them is what lets a coverage check tell a decision apart from an oversight.')
                    ->useAttributeAsKey('hook')
                    ->arrayPrototype()->scalarPrototype()->end()->end()
                    ->defaultValue(self::ungatedActionHookables())
                ->end()
                ->arrayNode('live_component_excluded')
                    ->info('Live components that deliberately require no permission, the live-component counterpart to "excluded_routes".')
                    ->scalarPrototype()->end()
                    ->defaultValue(self::LIVE_COMPONENT_EXCLUDED)
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }
}
