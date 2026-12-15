<?php

declare(strict_types=1);

namespace Tests\Odiseo\SyliusRbacPlugin\Unit\Command;

use Doctrine\Common\Collections\ArrayCollection;
use Odiseo\SyliusRbacPlugin\Command\AdministratorPermissionDiagnostic;
use Odiseo\SyliusRbacPlugin\Command\DebugPermissionsCommand;
use Odiseo\SyliusRbacPlugin\Entity\AdministrationRoleAwareInterface;
use Odiseo\SyliusRbacPlugin\Entity\AdministrationRoleInterface;
use Odiseo\SyliusRbacPlugin\Permission\Discovery\DiscoveredPermissions;
use Odiseo\SyliusRbacPlugin\Permission\Discovery\OrphanedRolePermissionFinder;
use Odiseo\SyliusRbacPlugin\Permission\Discovery\OrphanedRouteFinder;
use Odiseo\SyliusRbacPlugin\Permission\Discovery\PermissionDiscovererInterface;
use Odiseo\SyliusRbacPlugin\Permission\EntityAutocompletePermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolver;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Permission\PermissionPattern;
use Odiseo\SyliusRbacPlugin\Permission\PermissionRegistry;
use Odiseo\SyliusRbacPlugin\Permission\RoutePermissionMapInterface;
use Odiseo\SyliusRbacPlugin\Repository\AdministrationRoleRepositoryInterface;
use Odiseo\SyliusRbacPlugin\Security\Api\ApiOperationPermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Security\EffectivePermissionsProvider;
use Odiseo\SyliusRbacPlugin\Security\Scope\ScopeResolverInterface;
use Odiseo\SyliusRbacPlugin\Security\Scope\UnrestrictedScopeResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

final class AdministratorPermissionDiagnosticTest extends TestCase
{
    public function testItSummarizesAssignedRolesAndEffectivePatternsForAnAdministrator(): void
    {
        $role = $this->createRole('catalog_manager', ['sylius.product.*']);
        $admin = $this->createAdministrator([$role]);

        $tester = $this->runCommand(
            ['--administrator' => 'alice@example.com'],
            administratorsByEmail: ['alice@example.com' => $admin],
        );

        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('CLI RBAC diagnostic only', $output);
        self::assertStringContainsString('catalog_manager', $output);
        self::assertStringContainsString('sylius.product.*', $output);
    }

    public function testItPrefersUsernameLookupBeforeEmailForAdministratorDiagnostics(): void
    {
        $byUsername = $this->createAdministrator([$this->createRole('username_role', ['sylius.product.index'])]);
        $byEmail = $this->createAdministrator([$this->createRole('email_role', ['sylius.order.index'])]);

        $tester = $this->runCommand(
            ['--administrator' => 'alice@example.com'],
            administratorsByUsername: ['alice@example.com' => $byUsername],
            administratorsByEmail: ['alice@example.com' => $byEmail],
        );

        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('username_role', $output);
        self::assertStringNotContainsString('email_role', $output);
    }

    public function testItDiagnosesAnExactPermissionGrant(): void
    {
        $role = $this->createRole('product_editor', ['sylius.product.update']);
        $admin = $this->createAdministrator([$role]);

        $tester = $this->runCommand(
            ['--administrator' => 'alice', '--permission' => 'sylius.product.update'],
            administratorsByUsername: ['alice' => $admin],
        );

        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Resolved permission: sylius.product.update', $output);
        self::assertStringContainsString('product_editor', $output);
        self::assertStringContainsString('sylius.product.update (exact)', $output);
        self::assertStringContainsString('RBAC decision: granted.', $output);
    }

    public function testItDiagnosesAWildcardPermissionGrant(): void
    {
        $role = $this->createRole('catalog_manager', ['sylius.product.*']);
        $admin = $this->createAdministrator([$role]);

        $tester = $this->runCommand(
            ['--administrator' => 'alice', '--permission' => 'sylius.product.update'],
            administratorsByUsername: ['alice' => $admin],
        );

        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('catalog_manager', $output);
        self::assertStringContainsString('sylius.product.* (wildcard)', $output);
        self::assertStringContainsString('RBAC decision: granted.', $output);
    }

    public function testItDiagnosesADenialAsASuccessfulInspection(): void
    {
        $role = $this->createRole('sales_manager', ['sylius.order.*']);
        $admin = $this->createAdministrator([$role]);

        $tester = $this->runCommand(
            ['--administrator' => 'alice', '--permission' => 'sylius.product.update'],
            administratorsByUsername: ['alice' => $admin],
        );

        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('RBAC decision: denied', $output);
    }

    public function testItFailsWhenAdministratorDoesNotExist(): void
    {
        $tester = $this->runCommand(
            ['--administrator' => 'ghost'],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No administrator found with username or email "ghost".', $tester->getDisplay());
    }

    public function testItReportsContextNeededWithoutCallingACustomScopeResolver(): void
    {
        $role = $this->createRole('catalog_manager', ['sylius.product.*']);
        $admin = $this->createAdministrator([$role]);

        $scopeResolver = $this->createMock(ScopeResolverInterface::class);
        $scopeResolver->expects(self::never())->method('isInScope');

        $tester = $this->runCommand(
            ['--administrator' => 'alice', '--permission' => 'sylius.product.update'],
            administratorsByUsername: ['alice' => $admin],
            scopeResolver: $scopeResolver,
        );

        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('RBAC decision: context needed', $output);
        self::assertStringNotContainsString('RBAC decision: granted', $output);
    }

    public function testItStillDiagnosesDenialWhenACustomScopeResolverIsConfigured(): void
    {
        $role = $this->createRole('sales_manager', ['sylius.order.*']);
        $admin = $this->createAdministrator([$role]);

        $scopeResolver = $this->createMock(ScopeResolverInterface::class);
        $scopeResolver->expects(self::never())->method('isInScope');

        $tester = $this->runCommand(
            ['--administrator' => 'alice', '--permission' => 'sylius.product.update'],
            administratorsByUsername: ['alice' => $admin],
            scopeResolver: $scopeResolver,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('RBAC decision: denied', $tester->getDisplay());
    }

    public function testItResolvesRouteSelectorForAnAdministrator(): void
    {
        $role = $this->createRole('catalog_manager', ['sylius.product.*']);
        $admin = $this->createAdministrator([$role]);

        $tester = $this->runCommand(
            ['route' => 'sylius_admin_product_update', '--administrator' => 'alice'],
            declaredPermissions: ['sylius_admin_product_update' => 'sylius.product.update'],
            existingRoutes: ['sylius_admin_product_update'],
            administratorsByUsername: ['alice' => $admin],
        );

        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Resolved permission: sylius.product.update', $output);
        self::assertStringContainsString('RBAC decision: granted.', $output);
    }

    #[DataProvider('apiRouteCases')]
    public function testItUsesAdminApiPermissionResolution(string $path, ?string $declaration, bool $excluded, string $expected): void
    {
        $route = 'app_api_products';
        $resource = \stdClass::class;
        $operation = 'app_api_products_get';
        $resolver = $this->createMock(ApiOperationPermissionResolverInterface::class);
        $resolver->expects('sylius.product.index' === $expected ? self::once() : self::never())
            ->method('resolve')
            ->with($resource, $operation)
            ->willReturn('sylius.product.index');

        $tester = $this->runCommand(
            ['--administrator' => 'alice', 'route' => $route],
            declaredPermissions: null === $declaration ? [] : [$route => $declaration],
            excludedRoutes: $excluded ? [$route] : [],
            administratorsByUsername: ['alice' => $this->createAdministrator([$this->createRole('catalog', ['sylius.product.*'])])],
            extraRoutes: [$route => new Route($path, ['_api_resource_class' => $resource, '_api_operation_name' => $operation])],
            apiOperationResolver: $resolver,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Resolved permission: ' . $expected, $tester->getDisplay());
        if (str_starts_with($expected, 'sylius.')) {
            self::assertStringContainsString('sylius.product.* (wildcard)', $tester->getDisplay());
        }
    }

    /** @return iterable<string, array{string, ?string, bool, string}> */
    public static function apiRouteCases(): iterable
    {
        yield 'derived admin permission' => ['/service/backoffice/products', null, false, 'sylius.product.index'];
        yield 'explicit declaration wins' => ['/service/backoffice/products', 'sylius.product.show', false, 'sylius.product.show'];
        yield 'exclusion wins' => ['/service/backoffice/products', 'sylius.product.show', true, 'none (excluded route)'];
        yield 'shop API is outside the scope' => ['/service/shop/products', 'sylius.product.show', false, 'none (outside admin listener scope)'];
    }

    #[DataProvider('controllerRouteCases')]
    public function testItDistinguishesListenerAndControllerChecks(string $path, ?string $declaration, bool $excluded, string $expected): void
    {
        $route = 'app_resource';
        $tester = $this->runCommand(
            ['--administrator' => 'alice', 'route' => $route],
            declaredPermissions: null === $declaration ? [] : [$route => $declaration],
            excludedRoutes: $excluded ? [$route] : [],
            administratorsByUsername: ['alice' => $this->createAdministrator([$this->createRole('catalog', ['sylius.product.*'])])],
            extraRoutes: [$route => new Route($path, ['_sylius' => ['permission' => true]])],
        );

        $output = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString($expected, $output);
        self::assertStringNotContainsString('RBAC decision: granted', $output);
    }

    /** @return iterable<string, array{string, ?string, bool, string}> */
    public static function controllerRouteCases(): iterable
    {
        yield 'excluded' => ['/backoffice/products', null, true, 'excluded from the admin listeners'];
        yield 'declared' => ['/backoffice/products', 'sylius.product.show', false, 'Route declaration decision: granted'];
        yield 'unresolved' => ['/backoffice/products', null, false, 'The controller permission could not be resolved'];
        yield 'shop' => ['/shop/products', 'sylius.product.show', false, 'outside admin listener scope'];
    }

    public function testItHandlesExcludedUnmappedAndSharedRoutesWithoutFalselyReportingGranted(): void
    {
        $admin = $this->createAdministrator([$this->createRole('super_admin', ['*.*.*'])]);

        $excluded = $this->runCommand(
            ['route' => 'sylius_admin_login', '--administrator' => 'alice'],
            excludedRoutes: ['sylius_admin_login'],
            existingRoutes: ['sylius_admin_login'],
            administratorsByUsername: ['alice' => $admin],
        );
        self::assertSame(Command::SUCCESS, $excluded->getStatusCode());
        self::assertStringContainsString('excluded route', $excluded->getDisplay());
        self::assertStringNotContainsString('RBAC decision: granted', $excluded->getDisplay());

        $unmapped = $this->runCommand(
            ['route' => 'app_unmapped', '--administrator' => 'alice'],
            existingRoutes: ['app_unmapped'],
            administratorsByUsername: ['alice' => $admin],
        );
        self::assertSame(Command::SUCCESS, $unmapped->getStatusCode());
        self::assertStringContainsString('unmapped route', $unmapped->getDisplay());
        self::assertStringNotContainsString('RBAC decision: granted', $unmapped->getDisplay());

        $sharedLive = $this->runCommand(
            ['route' => LiveComponentPermissionResolverInterface::ROUTE, '--administrator' => 'alice'],
            existingRoutes: [LiveComponentPermissionResolverInterface::ROUTE],
            administratorsByUsername: ['alice' => $admin],
        );
        self::assertSame(Command::SUCCESS, $sharedLive->getStatusCode());
        self::assertStringContainsString('--component', $sharedLive->getDisplay());
        self::assertStringNotContainsString('RBAC decision: granted', $sharedLive->getDisplay());

        $sharedAutocomplete = $this->runCommand(
            ['route' => EntityAutocompletePermissionResolverInterface::ROUTE, '--administrator' => 'alice'],
            existingRoutes: [EntityAutocompletePermissionResolverInterface::ROUTE],
            administratorsByUsername: ['alice' => $admin],
        );
        self::assertSame(Command::SUCCESS, $sharedAutocomplete->getStatusCode());
        self::assertStringContainsString('lookup context', $sharedAutocomplete->getDisplay());
        self::assertStringNotContainsString('RBAC decision: granted', $sharedAutocomplete->getDisplay());
    }

    public function testItResolvesLiveComponentSelectorWithDefaultAndExplicitAction(): void
    {
        $admin = $this->createAdministrator([$this->createRole('taxon_reader', ['sylius.taxon.index'])]);
        $liveResolver = new LiveComponentPermissionResolver();

        $defaultGet = $this->runCommand(
            ['--administrator' => 'alice', '--component' => LiveComponentPermissionResolverInterface::TAXON_TREE_COMPONENT],
            administratorsByUsername: ['alice' => $admin],
            liveComponentResolver: $liveResolver,
        );
        self::assertSame(Command::SUCCESS, $defaultGet->getStatusCode());
        self::assertStringContainsString('Resolved permission: sylius.taxon.index', $defaultGet->getDisplay());
        self::assertStringContainsString('RBAC decision: granted.', $defaultGet->getDisplay());

        $moveUp = $this->runCommand(
            [
                '--administrator' => 'alice',
                '--component' => LiveComponentPermissionResolverInterface::TAXON_TREE_COMPONENT,
                '--action' => 'moveUp',
            ],
            administratorsByUsername: ['alice' => $admin],
            liveComponentResolver: $liveResolver,
        );
        self::assertSame(Command::SUCCESS, $moveUp->getStatusCode());
        self::assertStringContainsString('Resolved permission: sylius.taxon.update', $moveUp->getDisplay());
        self::assertStringContainsString('RBAC decision: denied', $moveUp->getDisplay());
    }

    public function testItHandlesExcludedAndUnmappedLiveComponentsWithoutFalselyReportingGranted(): void
    {
        $admin = $this->createAdministrator([$this->createRole('super_admin', ['*.*.*'])]);

        $excluded = $this->runCommand(
            ['--administrator' => 'alice', '--component' => 'app:ui:toggle'],
            administratorsByUsername: ['alice' => $admin],
            excludedLiveComponents: ['app:ui:toggle'],
        );
        self::assertSame(Command::SUCCESS, $excluded->getStatusCode());
        self::assertStringContainsString('excluded live component', $excluded->getDisplay());
        self::assertStringNotContainsString('RBAC decision: granted', $excluded->getDisplay());

        $unmapped = $this->runCommand(
            ['--administrator' => 'alice', '--component' => 'app:unknown:widget'],
            administratorsByUsername: ['alice' => $admin],
        );
        self::assertSame(Command::SUCCESS, $unmapped->getStatusCode());
        self::assertStringContainsString('unmapped live component', $unmapped->getDisplay());
        self::assertStringNotContainsString('RBAC decision: granted', $unmapped->getDisplay());
    }

    public function testABatchNeedsRequestContextEvenForAnAdministratorWithAllPermissions(): void
    {
        $admin = $this->createAdministrator([$this->createRole('super_admin', ['*.*.*'])]);
        $tester = $this->runCommand(
            ['--administrator' => 'alice', '--component' => 'sylius_admin:taxon:tree', '--action' => '_batch'],
            administratorsByUsername: ['alice' => $admin],
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('lookup context required', $tester->getDisplay());
        self::assertStringNotContainsString('RBAC decision: granted', $tester->getDisplay());
    }

    public function testItDoesNotInvokeACustomLiveComponentResolverWithoutARequest(): void
    {
        $admin = $this->createAdministrator([$this->createRole('super_admin', ['*.*.*'])]);
        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');

        $tester = $this->runCommand(
            ['--administrator' => 'alice', '--component' => 'sylius_admin:taxon:tree'],
            administratorsByUsername: ['alice' => $admin],
            liveComponentResolver: $resolver,
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('lookup context required', $tester->getDisplay());
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('provideInvalidOptionCombinations')]
    public function testItRejectsInvalidOptionCombinationsAndMalformedIdentifiers(array $input): void
    {
        $admin = $this->createAdministrator([$this->createRole('super_admin', ['*.*.*'])]);

        $tester = $this->runCommand(
            $input,
            existingRoutes: ['sylius_admin_product_update'],
            administratorsByUsername: ['alice' => $admin],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideInvalidOptionCombinations(): iterable
    {
        yield 'permission without administrator' => [['--permission' => 'sylius.product.index']];
        yield 'component without administrator' => [['--component' => 'sylius_admin:taxon:tree']];
        yield 'action without administrator' => [['--action' => 'moveUp']];
        yield 'action without component' => [['--administrator' => 'alice', '--action' => 'moveUp']];
        yield 'route and permission together' => [[
            'route' => 'sylius_admin_product_update',
            '--administrator' => 'alice',
            '--permission' => 'sylius.product.update',
        ]];
        yield 'permission and component together' => [[
            '--administrator' => 'alice',
            '--permission' => 'sylius.product.update',
            '--component' => 'sylius_admin:taxon:tree',
        ]];
        yield 'administrator with strict' => [['--administrator' => 'alice', '--strict' => true]];
        yield 'administrator with subject' => [['--administrator' => 'alice', '--subject' => 'sylius.product']];
        yield 'invalid permission identifier' => [['--administrator' => 'alice', '--permission' => 'not_valid']];
        yield 'empty administrator' => [['--administrator' => '   ']];
        yield 'empty component' => [['--administrator' => 'alice', '--component' => '']];
        yield 'empty action' => [['--administrator' => 'alice', '--component' => 'sylius_admin:taxon:tree', '--action' => '']];
    }

    /** @param list<string> $patterns */
    private function createRole(string $code, array $patterns): AdministrationRoleInterface
    {
        $role = $this->createMock(AdministrationRoleInterface::class);
        $role->method('getCode')->willReturn($code);
        $role->method('getPermissionPatterns')->willReturn(array_map(
            static fn (string $pattern): PermissionPattern => PermissionPattern::fromString($pattern),
            $patterns,
        ));

        return $role;
    }

    /** @param list<AdministrationRoleInterface> $roles */
    private function createAdministrator(array $roles): AdministrationRoleAwareInterface
    {
        $administrator = $this->createMock(AdministrationRoleAwareInterface::class);
        $administrator->method('getAdministrationRoles')->willReturn(new ArrayCollection($roles));

        return $administrator;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $declaredPermissions
     * @param list<string> $excludedRoutes
     * @param list<string> $existingRoutes route names the router knows about
     * @param array<string, AdministrationRoleAwareInterface> $administratorsByUsername
     * @param array<string, AdministrationRoleAwareInterface> $administratorsByEmail
     * @param list<string> $excludedLiveComponents
     * @param array<string, Route> $extraRoutes
     */
    private function runCommand(
        array $input = [],
        array $declaredPermissions = [],
        array $excludedRoutes = [],
        array $existingRoutes = [],
        array $administratorsByUsername = [],
        array $administratorsByEmail = [],
        ?LiveComponentPermissionResolverInterface $liveComponentResolver = null,
        ?ScopeResolverInterface $scopeResolver = null,
        array $excludedLiveComponents = [],
        array $extraRoutes = [],
        ?ApiOperationPermissionResolverInterface $apiOperationResolver = null,
    ): CommandTester {
        $discoverer = $this->createStub(PermissionDiscovererInterface::class);
        $discoverer->method('discover')->willReturn(new DiscoveredPermissions([], []));

        $collection = new RouteCollection();

        foreach ($existingRoutes as $name) {
            $collection->add($name, new Route('/backoffice/fake'));
        }

        foreach ($extraRoutes as $name => $route) {
            $collection->add($name, $route);
        }

        $router = $this->createMock(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($collection);

        $routeMap = $this->createMock(RoutePermissionMapInterface::class);
        $routeMap->method('isExcluded')->willReturnCallback(
            static fn (string $name): bool => in_array($name, $excludedRoutes, true),
        );
        $routeMap->method('permissionFor')->willReturnCallback(
            static fn (string $name): ?string => $declaredPermissions[$name] ?? null,
        );

        $roleRepository = $this->createMock(AdministrationRoleRepositoryInterface::class);
        $roleRepository->method('findAll')->willReturn([]);

        /** @var RepositoryInterface<AdminUserInterface> $adminUserRepository */
        $adminUserRepository = $this->createMock(RepositoryInterface::class);
        $adminUserRepository->method('findOneBy')->willReturnCallback(
            static function (array $criteria) use ($administratorsByUsername, $administratorsByEmail): ?object {
                if (isset($criteria['username']) && is_string($criteria['username'])) {
                    return $administratorsByUsername[$criteria['username']] ?? null;
                }

                if (isset($criteria['email']) && is_string($criteria['email'])) {
                    return $administratorsByEmail[$criteria['email']] ?? null;
                }

                return null;
            },
        );

        $command = new DebugPermissionsCommand(
            $discoverer,
            new OrphanedRouteFinder($router),
            new OrphanedRolePermissionFinder(new PermissionRegistry(), $roleRepository),
            $routeMap,
            $roleRepository,
            $router,
            $declaredPermissions,
            $excludedRoutes,
        );
        $command->setAdministratorDiagnostic(new AdministratorPermissionDiagnostic(
            $adminUserRepository,
            new EffectivePermissionsProvider(),
            $liveComponentResolver ?? new LiveComponentPermissionResolver(),
            $scopeResolver ?? new UnrestrictedScopeResolver(),
            $routeMap,
            $router,
            $excludedLiveComponents,
            $apiOperationResolver ?? $this->createStub(ApiOperationPermissionResolverInterface::class),
            $declaredPermissions,
            '/service',
            'backoffice',
        ));
        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }
}
