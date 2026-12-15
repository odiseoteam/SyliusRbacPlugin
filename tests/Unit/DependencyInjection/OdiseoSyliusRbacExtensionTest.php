<?php

declare(strict_types=1);

namespace Tests\Odiseo\SyliusRbacPlugin\Unit\DependencyInjection;

use Odiseo\SyliusRbacPlugin\DependencyInjection\OdiseoSyliusRbacExtension;
use Odiseo\SyliusRbacPlugin\Permission\Discovery\DeclaredPermissionDiscoverer;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolver;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Permission\PermissionIdentifier;
use Odiseo\SyliusRbacPlugin\Permission\PermissionRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

final class OdiseoSyliusRbacExtensionTest extends TestCase
{
    public function testItLoadsThePluginServicesFromTheRootConfigDirectory(): void
    {
        $container = $this->load();

        self::assertTrue($container->hasDefinition('odiseo_rbac.event_listener.admin.menu_builder'));
        self::assertTrue($container->hasDefinition('odiseo_rbac.form.type.administration_role'));
        self::assertTrue($container->hasDefinition('odiseo_rbac.permission.registry'));
        self::assertTrue($container->hasDefinition('odiseo_rbac.command.debug_permissions'));
    }

    /**
     * The declarations are prepended by the extension rather than left to the application's
     * imports. Everything else the plugin ships degrades visibly when `config/config.yaml` is
     * not imported; these are the only thing standing between an administrator and the
     * impersonation endpoint, so they cannot be optional.
     */
    public function testItShipsTheRoutePermissionDeclarationsWithoutTheApplicationImportingAnything(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($extension = new OdiseoSyliusRbacExtension());

        $extension->prepend($container);

        $configs = $container->getExtensionConfig('odiseo_sylius_rbac');

        self::assertNotSame([], $configs, 'the extension prepended no configuration at all');

        $routePermissions = self::prependedKey($container, 'route_permissions');

        self::assertArrayHasKey('sylius_admin_impersonate_user', $routePermissions);
        self::assertSame('sylius.impersonation.execute', $routePermissions['sylius_admin_impersonate_user']['permission']);
    }

    public function testTheRoutesLeftDeliberatelyOpenAreShippedToo(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($extension = new OdiseoSyliusRbacExtension());

        $extension->prepend($container);

        $excludedRoutes = self::prependedKey($container, 'excluded_routes');

        self::assertContains('sylius_admin_login', $excludedRoutes);
        self::assertContains('sylius_admin_logout', $excludedRoutes);
    }

    public function testDeclarationsBecomeTheParametersTheDiscoverersRead(): void
    {
        $container = $this->load([[
            'route_permissions' => [
                'some_admin_route' => ['permission' => 'sylius.thing.view', 'group' => 'administration'],
            ],
            'excluded_routes' => ['some_excluded_route'],
        ]]);

        self::assertSame(
            ['some_admin_route' => ['identifier' => 'sylius.thing.view', 'label' => null, 'group' => 'administration']],
            $container->getParameter('odiseo_rbac.declared_permissions'),
        );
    }

    public function testStandaloneDeclaredPermissionsAreIncludedWithoutAffectingRoutes(): void
    {
        $container = $this->load([
            [
                'route_permissions' => [
                    'some_admin_route' => [
                        'permission' => 'app.widget.index',
                        'label' => 'app.ui.route_label',
                        'group' => 'catalog',
                    ],
                ],
                'declared_permissions' => [
                    'app.widget.archive' => [
                        'label' => 'app.ui.widget_archive',
                        'group' => 'catalog',
                    ],
                    'app.widget.export' => null,
                    'app.widget.index' => [
                        'label' => 'app.ui.override_label',
                    ],
                ],
            ],
            [
                'declared_permissions' => [
                    'app.widget.export' => [
                        'group' => 'sales',
                    ],
                ],
            ],
        ]);

        self::assertSame(
            [
                'some_admin_route' => [
                    'identifier' => 'app.widget.index',
                    'label' => 'app.ui.route_label',
                    'group' => 'catalog',
                ],
                'declared_permissions::app.widget.archive' => [
                    'identifier' => 'app.widget.archive',
                    'label' => 'app.ui.widget_archive',
                    'group' => 'catalog',
                ],
                'declared_permissions::app.widget.export' => [
                    'identifier' => 'app.widget.export',
                    'label' => null,
                    'group' => 'sales',
                ],
                'declared_permissions::app.widget.index' => [
                    'identifier' => 'app.widget.index',
                    'label' => 'app.ui.override_label',
                    'group' => null,
                ],
            ],
            $container->getParameter('odiseo_rbac.declared_permissions'),
        );
        self::assertSame(
            ['some_admin_route' => 'app.widget.index'],
            $container->getParameter('odiseo_rbac.route_identifiers'),
        );
        self::assertSame(
            ['some_admin_route', 'sylius_admin_entity_autocomplete', 'sylius_admin_live_component'],
            $container->getParameter('odiseo_rbac.handled_routes'),
        );
    }

    public function testItRejectsNonStringStandalonePermissionMetadata(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load([['declared_permissions' => ['app.widget.export' => ['label' => 42]]]]);
    }

    public function testStandaloneDeclaredPermissionIsAvailableInRegistryAndUsableByLiveMappings(): void
    {
        $container = $this->load([[
            'declared_permissions' => [
                'app.widget.archive' => [
                    'label' => 'app.ui.widget_archive',
                    'group' => 'catalog',
                ],
            ],
            'live_component_action_permissions' => [
                'app_admin:widget:panel' => [
                    'archive' => 'app.widget.archive',
                ],
            ],
        ]]);

        $router = $this->createMock(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn(new RouteCollection());

        /** @var array<string, array{identifier: string, label?: string|null, group?: string|null}> $declarations */
        $declarations = $container->getParameter('odiseo_rbac.declared_permissions');
        $registry = new PermissionRegistry((new DeclaredPermissionDiscoverer($router, $declarations))->discover()->definitions);

        /** @var array<string, string> $componentPermissions */
        $componentPermissions = $container->getParameter('odiseo_rbac.live_component_permissions');
        /** @var array<string, array<string, string>> $actionPermissions */
        $actionPermissions = $container->getParameter('odiseo_rbac.live_component_action_permissions');
        $resolver = new LiveComponentPermissionResolver($componentPermissions, $actionPermissions);

        $resolved = $resolver->resolve('app_admin:widget:panel', 'archive');

        self::assertSame('app.widget.archive', $resolved);

        $identifier = PermissionIdentifier::fromString($resolved);
        self::assertTrue($registry->has($identifier));
        self::assertSame('app.ui.widget_archive', $registry->get($identifier)->label);
        self::assertSame('catalog', $registry->get($identifier)->group);
    }

    /**
     * Both lists feed the same parameter because a route is "handled" either way: the discoverer
     * has to stay quiet about it, or it ends up telling people to declare what they declared.
     */
    public function testBothDeclaredAndExcludedRoutesCountAsHandled(): void
    {
        $container = $this->load([[
            'route_permissions' => ['some_admin_route' => ['permission' => 'sylius.thing.view']],
            'excluded_routes' => ['some_excluded_route'],
        ]]);

        self::assertSame(
            ['some_admin_route', 'some_excluded_route', 'sylius_admin_entity_autocomplete', 'sylius_admin_live_component'],
            $container->getParameter('odiseo_rbac.handled_routes'),
        );
    }

    /**
     * A route only some installations ship is declared with the package that owns it. Without
     * the package the route is not there either, so keeping the declaration would mean carrying
     * a permission nothing can reach and reporting it orphaned on every debug run.
     */
    public function testADeclarationIsDroppedWhenThePackageItNamesIsNotInstalled(): void
    {
        $container = $this->load([[
            'route_permissions' => [
                'route_from_a_plugin_nobody_installed' => [
                    'permission' => 'some_vendor.thing.view',
                    'package' => 'some-vendor/a-plugin-that-is-not-installed',
                ],
            ],
        ]]);

        self::assertSame([], $container->getParameter('odiseo_rbac.declared_permissions'));
        self::assertNotContains(
            'route_from_a_plugin_nobody_installed',
            $container->getParameter('odiseo_rbac.handled_routes'),
        );
    }

    /** Absence is the only thing that excuses it: an installed package is checked like any other. */
    public function testADeclarationIsKeptWhenThePackageItNamesIsInstalled(): void
    {
        $container = $this->load([[
            'route_permissions' => [
                'route_from_an_installed_plugin' => [
                    'permission' => 'sylius.thing.view',
                    'package' => 'sylius/sylius',
                ],
            ],
        ]]);

        self::assertArrayHasKey(
            'route_from_an_installed_plugin',
            $container->getParameter('odiseo_rbac.declared_permissions'),
        );
    }

    /**
     * All of them, not any. A route one plugin registers only while a second one is installed is
     * gone as soon as either leaves, so a declaration naming two packages needs both.
     */
    public function testADeclarationNamingSeveralPackagesNeedsEveryOneOfThem(): void
    {
        $container = $this->load([[
            'route_permissions' => [
                'route_from_an_integration_between_two_plugins' => [
                    'permission' => 'sylius.thing.view',
                    'package' => ['sylius/sylius', 'some-vendor/a-plugin-that-is-not-installed'],
                ],
            ],
        ]]);

        self::assertSame([], $container->getParameter('odiseo_rbac.declared_permissions'));
    }

    /**
     * A schema default is dropped the moment the node is set anywhere: declaring one section used
     * to lose `rbac`, and redeclaring a Sylius section lost the other four.
     */
    public function testAnApplicationDeclaringItsOwnLegacySectionKeepsTheOnesThePluginShips(): void
    {
        $sections = $this->loadWithPrepended([[
            'custom_sections' => ['unified_orders' => ['app_component_unified_orders']],
        ]])->getParameter('odiseo_rbac.legacy_section_routes');

        self::assertArrayHasKey('unified_orders', $sections);
        self::assertArrayHasKey('rbac', $sections);
        self::assertArrayHasKey('catalog_management', $sections);
        self::assertArrayHasKey('sales_management', $sections);
    }

    /**
     * Prefixes are added to the section, not replaced: the roles being migrated were granted over
     * both halves.
     */
    public function testPrefixesAnApplicationAddsToASyliusSectionJoinTheOnesAlreadyThere(): void
    {
        $sections = $this->loadWithPrepended([[
            'sylius_sections' => ['sales_management' => ['app_admin_dispatch']],
        ]])->getParameter('odiseo_rbac.legacy_section_routes');

        self::assertContains('sylius_admin_order', $sections['sales_management']);
        self::assertContains('app_admin_dispatch', $sections['sales_management']);
    }

    public function testLiveComponentActionPermissionsDefaultToEmptyAndWireIntoTheResolver(): void
    {
        $container = $this->load();

        self::assertSame([], $container->getParameter('odiseo_rbac.live_component_permissions'));
        self::assertSame([], $container->getParameter('odiseo_rbac.live_component_action_permissions'));

        $definition = $container->getDefinition('odiseo_rbac.permission.live_component_resolver');
        self::assertSame(
            [
                '%odiseo_rbac.live_component_permissions%',
                '%odiseo_rbac.live_component_action_permissions%',
            ],
            $definition->getArguments(),
        );
        self::assertSame(
            'odiseo_rbac.permission.live_component_resolver',
            (string) $container->getAlias(LiveComponentPermissionResolverInterface::class),
        );
    }

    public function testLiveComponentActionPermissionsMergeByComponentAndActionWhilePreservingKeys(): void
    {
        $container = $this->load([
            [
                'live_component_action_permissions' => [
                    'acme-plugin:widget-panel' => [
                        'get' => 'acme.widget.index',
                        'move-up' => 'acme.widget.reorder',
                        'moveUp' => 'acme.widget.move_up',
                    ],
                ],
            ],
            [
                'live_component_action_permissions' => [
                    'acme-plugin:widget-panel' => [
                        'move-up' => 'acme.widget.custom_reorder',
                        'archiveItem' => 'acme.widget.archive',
                    ],
                    'acme-plugin:other-panel' => [
                        'export' => 'acme.other.export',
                    ],
                ],
            ],
        ]);

        self::assertSame(
            [
                'acme-plugin:widget-panel' => [
                    'get' => 'acme.widget.index',
                    'move-up' => 'acme.widget.custom_reorder',
                    'moveUp' => 'acme.widget.move_up',
                    'archiveItem' => 'acme.widget.archive',
                ],
                'acme-plugin:other-panel' => [
                    'export' => 'acme.other.export',
                ],
            ],
            $container->getParameter('odiseo_rbac.live_component_action_permissions'),
        );
    }

    public function testActionOnlyLiveComponentsAreIncludedInMappedComponentsCoverage(): void
    {
        $container = $this->load([[
            'live_component_permissions' => [
                'app_admin:shared:form' => 'app.shared.update',
            ],
            'live_component_action_permissions' => [
                'app_admin:shared:form' => ['delete' => 'app.shared.delete'],
                'app_admin:action_only:panel' => ['archive' => 'app.panel.archive'],
            ],
        ]]);

        /** @var list<string> $mapped */
        $mapped = $container->getParameter('odiseo_rbac.mapped_live_components');

        self::assertContains('app_admin:shared:form', $mapped);
        self::assertContains('app_admin:action_only:panel', $mapped);
        self::assertContains('sylius_admin:dashboard:channel_selector', $mapped);
        self::assertContains(LiveComponentPermissionResolverInterface::TAXON_TREE_COMPONENT, $mapped);
        self::assertCount(1, array_keys($mapped, 'app_admin:shared:form', true));
    }

    /** @param array<string, mixed> $actionPermissions */
    #[DataProvider('invalidLiveComponentActionPermissions')]
    public function testItRejectsInvalidLiveComponentActionPermissions(array $actionPermissions): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load([[
            'live_component_action_permissions' => $actionPermissions,
        ]]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidLiveComponentActionPermissions(): iterable
    {
        yield 'empty component map' => [['app_admin:widget:panel' => []]];
        yield 'reserved _batch action' => [['app_admin:widget:panel' => ['_batch' => 'app.widget.batch']]];
        yield 'reserved _batch alongside valid action' => [['app_admin:widget:panel' => [
            'get' => 'app.widget.index',
            '_batch' => 'app.widget.batch',
        ]]];
        yield 'empty permission string' => [['app_admin:widget:panel' => ['archive' => '']]];
        yield 'whitespace-only permission string' => [['app_admin:widget:panel' => ['archive' => '   ']]];
        yield 'permission with surrounding whitespace' => [['app_admin:widget:panel' => ['archive' => ' app.widget.archive ']]];
        yield 'null permission' => [['app_admin:widget:panel' => ['archive' => null]]];
        yield 'integer permission' => [['app_admin:widget:panel' => ['archive' => 123]]];
        yield 'boolean permission' => [['app_admin:widget:panel' => ['archive' => true]]];
    }

    /**
     * As an application goes through it: the prepended files first, its own config on top.
     *
     * @param list<array<string, mixed>> $configs
     */
    private function loadWithPrepended(array $configs): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerExtension($extension = new OdiseoSyliusRbacExtension());

        $extension->prepend($container);
        $extension->load(
            [...$container->getExtensionConfig('odiseo_sylius_rbac'), ...$configs],
            $container,
        );

        return $container;
    }

    /**
     * One key across everything prepended; which index a file lands at is an implementation detail.
     *
     * @return array<mixed>
     */
    private static function prependedKey(ContainerBuilder $container, string $key): array
    {
        $values = [];

        foreach ($container->getExtensionConfig('odiseo_sylius_rbac') as $config) {
            $values = [...$values, ...($config[$key] ?? [])];
        }

        return $values;
    }

    /** @param list<array<string, mixed>> $configs */
    private function load(array $configs = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        (new OdiseoSyliusRbacExtension())->load($configs, $container);

        return $container;
    }
}
