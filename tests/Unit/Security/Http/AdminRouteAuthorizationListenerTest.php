<?php

declare(strict_types=1);

namespace Tests\Odiseo\SyliusRbacPlugin\Unit\Security\Http;

use Odiseo\SyliusRbacPlugin\Permission\EntityAutocompletePermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolver;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Security\Http\AdminRouteAuthorizationListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class AdminRouteAuthorizationListenerTest extends TestCase
{
    private const DECLARED = ['sylius_admin_impersonate_user' => 'sylius.impersonation.execute'];

    private const PUBLIC_ROUTES = ['sylius_admin_login'];

    /** Nothing else ever reads the route_permissions declarations. */
    public function testItEnforcesADeclaredPermission(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessageMatches('/sylius\.impersonation\.execute/');

        $this->listen('sylius_admin_impersonate_user', '/admin/impersonate', granted: false);
    }

    public function testItLetsADeclaredPermissionThroughWhenGranted(): void
    {
        $this->listen('sylius_admin_impersonate_user', '/admin/impersonate', granted: true);

        $this->expectNotToPerformAssertions();
    }

    public function testAPublicRouteIsNeverChecked(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $this->listen('sylius_admin_login', '/admin/login', checker: $checker);
    }

    /**
     * The resource controller checks these with the identifier its own metadata builds. Checking
     * again here would either duplicate the work or, worse, disagree with it.
     */
    public function testARouteThatChecksItselfIsLeftAlone(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $this->listen('sylius_admin_product_index', '/admin/products/', checker: $checker, sylius: ['permission' => true]);
    }

    public function testAnUncoveredAdminRouteIsDeniedByDefault(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessageMatches('/no permission covers it/');

        $this->listen('some_plugin_admin_screen', '/admin/some-plugin/');
    }

    public function testAnUncoveredAdminRouteIsLetThroughWhenDenyingIsTurnedOff(): void
    {
        $this->listen('some_plugin_admin_screen', '/admin/some-plugin/', denyUnprotected: false);

        $this->expectNotToPerformAssertions();
    }

    /** Routes outside the admin path are none of this listener's business. */
    public function testItIgnoresEverythingOutsideTheAdmin(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $this->listen('sylius_shop_homepage', '/en_US/', checker: $checker);
    }

    /** A sub-request re-checking the same permission would turn a rendered fragment into a 403. */
    public function testItIgnoresSubRequests(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $this->listen('some_plugin_admin_screen', '/admin/whatever', checker: $checker, main: false);
    }

    /**
     * The route is shared by every autocomplete field, so its permission cannot be a single
     * declaration — it goes through the resolver instead.
     */
    public function testEntityAutocompleteIsCheckedAgainstWhatTheResolverResolves(): void
    {
        $resolver = $this->createMock(EntityAutocompletePermissionResolverInterface::class);
        $resolver->method('resolve')->with('sylius_admin_taxon')->willReturn('sylius.taxon.index');

        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::once())->method('isGranted')->with('sylius.taxon.index')->willReturn(true);

        $this->listen(
            EntityAutocompletePermissionResolverInterface::ROUTE,
            '/admin/autocomplete/sylius_admin_taxon',
            checker: $checker,
            resolver: $resolver,
            attributes: ['alias' => 'sylius_admin_taxon'],
        );
    }

    public function testEntityAutocompleteIsDeniedWhenTheResolvedPermissionIsNotGranted(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessageMatches('/sylius\.taxon\.index/');

        $resolver = $this->createMock(EntityAutocompletePermissionResolverInterface::class);
        $resolver->method('resolve')->willReturn('sylius.taxon.index');

        $this->listen(
            EntityAutocompletePermissionResolverInterface::ROUTE,
            '/admin/autocomplete/sylius_admin_taxon',
            granted: false,
            resolver: $resolver,
            attributes: ['alias' => 'sylius_admin_taxon'],
        );
    }

    /** Nothing to fall back to: an alias the resolver cannot place is denied, not let through. */
    public function testEntityAutocompleteIsDeniedWhenNothingCanBeResolved(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessageMatches('/No permission could be resolved/');

        $resolver = $this->createMock(EntityAutocompletePermissionResolverInterface::class);
        $resolver->method('resolve')->willReturn(null);

        $this->listen(
            EntityAutocompletePermissionResolverInterface::ROUTE,
            '/admin/autocomplete/some_third_party_alias',
            resolver: $resolver,
            attributes: ['alias' => 'some_third_party_alias'],
        );
    }

    /**
     * The route is shared by every live component, so its permission cannot be a single
     * declaration — it goes through the resolver instead.
     */
    public function testLiveComponentIsCheckedAgainstWhatTheResolverResolves(): void
    {
        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->method('resolve')->with('sylius_admin:taxon:form', 'get')->willReturn('sylius.taxon.update');

        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::once())->method('isGranted')->with('sylius.taxon.update')->willReturn(true);

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/sylius_admin:taxon:form',
            checker: $checker,
            liveComponentResolver: $resolver,
            attributes: ['_live_component' => 'sylius_admin:taxon:form', '_live_action' => 'get'],
        );
    }

    public function testLiveComponentIsDeniedWhenTheResolvedPermissionIsNotGranted(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessageMatches('/sylius\.taxon\.update/');

        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->method('resolve')->willReturn('sylius.taxon.update');

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/sylius_admin:taxon:tree/moveUp',
            granted: false,
            liveComponentResolver: $resolver,
            attributes: ['_live_component' => 'sylius_admin:taxon:tree', '_live_action' => 'moveUp'],
        );
    }

    /** Nothing to fall back to: a component the resolver cannot place is denied, not let through. */
    public function testLiveComponentIsDeniedWhenNothingCanBeResolved(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessageMatches('/No permission could be resolved/');

        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->method('resolve')->willReturn(null);

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/acme_plugin:widget:form',
            liveComponentResolver: $resolver,
            attributes: ['_live_component' => 'acme_plugin:widget:form', '_live_action' => 'get'],
        );
    }

    /** The live-component counterpart to a public route: never asked, resolver included. */
    public function testAnExcludedLiveComponentIsNeverChecked(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/sylius_admin:dashboard:channel_selector',
            checker: $checker,
            liveComponentResolver: $resolver,
            excludedLiveComponents: ['sylius_admin:dashboard:channel_selector'],
            attributes: ['_live_component' => 'sylius_admin:dashboard:channel_selector', '_live_action' => 'get'],
        );
    }

    public function testLiveComponentBatchChecksActionOverridesAndComponentFallbackBeforeDispatch(): void
    {
        $component = 'app_admin:supplier:panel';
        $resolver = new LiveComponentPermissionResolver(
            [$component => 'app.supplier.update'],
            [$component => ['delete' => 'app.supplier.delete']],
        );

        $checkedPermissions = [];
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::exactly(2))
            ->method('isGranted')
            ->willReturnCallback(static function (mixed $attribute) use (&$checkedPermissions): bool {
                $checkedPermissions[] = $attribute;

                return true;
            });

        $controllerInvoked = false;
        $response = $this->handleThroughHttpKernel(
            $this->createLiveBatchRequest($component, [['name' => 'rename'], ['name' => 'delete']]),
            $checker,
            $resolver,
            static function () use (&$controllerInvoked): Response {
                $controllerInvoked = true;

                return new Response('ok');
            },
        );

        self::assertTrue($controllerInvoked);
        self::assertSame('ok', $response->getContent());
        self::assertSame(['app.supplier.update', 'app.supplier.delete'], $checkedPermissions);
    }

    #[DataProvider('deniedBatchPermissions')]
    public function testLiveComponentBatchAbortsBeforeControllerWhenSecondActionIsDenied(
        ?string $secondPermission,
        string $expectedMessage,
    ): void {
        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::exactly(2))
            ->method('resolve')
            ->willReturnMap([
                ['sylius_admin:taxon:tree', 'moveUp', 'sylius.taxon.update'],
                ['sylius_admin:taxon:tree', 'delete', $secondPermission],
            ]);

        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::exactly(null === $secondPermission ? 1 : 2))
            ->method('isGranted')
            ->willReturnMap([
                ['sylius.taxon.update', null, true],
                ['sylius.taxon.delete', null, false],
            ]);

        $controllerInvoked = false;

        try {
            $this->handleThroughHttpKernel(
                $this->createLiveBatchRequest(
                    'sylius_admin:taxon:tree',
                    [['name' => 'moveUp'], ['name' => 'delete']],
                ),
                $checker,
                $resolver,
                static function () use (&$controllerInvoked): Response {
                    $controllerInvoked = true;

                    return new Response('should-not-run');
                },
            );
            self::fail('Expected AccessDeniedException was not thrown.');
        } catch (AccessDeniedException $exception) {
            self::assertStringContainsString($expectedMessage, $exception->getMessage());
        }

        self::assertFalse($controllerInvoked);
    }

    /** @return iterable<string, array{?string, string}> */
    public static function deniedBatchPermissions(): iterable
    {
        yield 'permission denied' => ['sylius.taxon.delete', 'Permission "sylius.taxon.delete" is required'];
        yield 'permission unresolved' => [null, 'No permission could be resolved'];
    }

    #[DataProvider('malformedBatchActions')]
    public function testLiveComponentBatchDeniesMalformedActionsOrReservedNamesWithoutCallingResolver(mixed $actions): void
    {
        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');

        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $attributes = [
            '_live_component' => 'sylius_admin:taxon:tree',
            '_live_action' => '_batch',
        ];
        if (null !== $actions) {
            $attributes['actions'] = $actions;
        }

        $this->expectException(AccessDeniedException::class);

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/sylius_admin:taxon:tree/_batch',
            checker: $checker,
            liveComponentResolver: $resolver,
            attributes: $attributes,
        );
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedBatchActions(): iterable
    {
        yield 'missing actions attribute' => [null];
        yield 'scalar actions attribute' => ['moveUp'];
        yield 'empty actions list' => [[]];
        yield 'non-list associative array' => [['first' => ['name' => 'moveUp']]];
        yield 'non-array entry' => [['moveUp']];
        yield 'entry missing name' => [[['args' => []]]];
        yield 'entry with non-string name' => [[['name' => 123]]];
        yield 'entry with empty name' => [[['name' => '']]];
        yield 'entry with whitespace-only name' => [[['name' => " \t\n "]]];
        yield 'reserved get action' => [[['name' => 'get']]];
        yield 'reserved _batch action' => [[['name' => '_batch']]];
        yield 'reserved _batch action after valid action' => [[['name' => 'moveUp'], ['name' => '_batch']]];
    }

    /** The listener reads Symfony UX's prepared `actions` attribute and never parses the request body. */
    public function testLiveComponentBatchDoesNotParseRequestBodyWhenActionsAttributeIsMissing(): void
    {
        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');

        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $request = Request::create(
            '/admin/en_US/_components/sylius_admin:taxon:tree/_batch',
            'POST',
            content: json_encode(['actions' => [['name' => 'moveUp']]], \JSON_THROW_ON_ERROR),
        );
        $request->attributes->set('_route', LiveComponentPermissionResolverInterface::ROUTE);
        $request->attributes->set('_live_component', 'sylius_admin:taxon:tree');
        $request->attributes->set('_live_action', '_batch');

        $this->expectException(AccessDeniedException::class);

        $this->handleThroughHttpKernel(
            $request,
            $checker,
            $resolver,
            static fn (): Response => new Response('should-not-run'),
        );
    }

    public function testAnExcludedLiveComponentIsNeverCheckedForBatchRequests(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/sylius_admin:dashboard:channel_selector/_batch',
            checker: $checker,
            liveComponentResolver: $resolver,
            excludedLiveComponents: ['sylius_admin:dashboard:channel_selector'],
            attributes: [
                '_live_component' => 'sylius_admin:dashboard:channel_selector',
                '_live_action' => '_batch',
                'actions' => [['name' => 'refresh']],
            ],
        );
    }

    public function testAnExcludedLiveComponentRouteIsNeverCheckedForBatchRequests(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/sylius_admin:taxon:tree/_batch',
            checker: $checker,
            liveComponentResolver: $resolver,
            excludedRoutes: [LiveComponentPermissionResolverInterface::ROUTE],
            attributes: [
                '_live_component' => 'sylius_admin:taxon:tree',
                '_live_action' => '_batch',
                'actions' => [['name' => 'moveUp']],
            ],
        );
    }

    public function testLiveComponentSubRequestsAreIgnored(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        $resolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');

        $this->listen(
            LiveComponentPermissionResolverInterface::ROUTE,
            '/admin/en_US/_components/sylius_admin:taxon:tree/moveUp',
            checker: $checker,
            main: false,
            liveComponentResolver: $resolver,
            attributes: [
                '_live_component' => 'sylius_admin:taxon:tree',
                '_live_action' => 'moveUp',
            ],
        );
    }

    /** @param list<array<string, mixed>> $actions */
    private function createLiveBatchRequest(string $component, array $actions): Request
    {
        $request = Request::create(sprintf('/admin/en_US/_components/%s/_batch', $component), 'POST');
        $request->attributes->set('_route', LiveComponentPermissionResolverInterface::ROUTE);
        $request->attributes->set('_live_component', $component);
        $request->attributes->set('_live_action', '_batch');
        $request->attributes->set('actions', $actions);

        return $request;
    }

    private function handleThroughHttpKernel(
        Request $request,
        AuthorizationCheckerInterface $checker,
        LiveComponentPermissionResolverInterface $liveComponentResolver,
        callable $controller,
    ): Response {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AdminRouteAuthorizationListener(
            $checker,
            self::DECLARED,
            self::PUBLIC_ROUTES,
            $this->createMock(EntityAutocompletePermissionResolverInterface::class),
            $liveComponentResolver,
        ));

        $controllerResolver = $this->createMock(ControllerResolverInterface::class);
        $controllerResolver->method('getController')->willReturn($controller);

        $kernel = new HttpKernel($dispatcher, $controllerResolver, argumentResolver: new ArgumentResolver());

        return $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    }

    private function listen(
        string $route,
        string $path,
        bool $granted = true,
        ?AuthorizationCheckerInterface $checker = null,
        array $sylius = [],
        bool $denyUnprotected = true,
        bool $main = true,
        ?EntityAutocompletePermissionResolverInterface $resolver = null,
        ?LiveComponentPermissionResolverInterface $liveComponentResolver = null,
        array $excludedLiveComponents = [],
        array $attributes = [],
        array $excludedRoutes = self::PUBLIC_ROUTES,
    ): void {
        if (null === $checker) {
            $checker = $this->createMock(AuthorizationCheckerInterface::class);
            $checker->method('isGranted')->willReturn($granted);
        }

        if (null === $resolver) {
            $resolver = $this->createMock(EntityAutocompletePermissionResolverInterface::class);
            $resolver->method('resolve')->willReturn(null);
        }

        if (null === $liveComponentResolver) {
            $liveComponentResolver = $this->createMock(LiveComponentPermissionResolverInterface::class);
            $liveComponentResolver->method('resolve')->willReturn(null);
        }

        $request = Request::create($path);
        $request->attributes->set('_route', $route);

        if ([] !== $sylius) {
            $request->attributes->set('_sylius', $sylius);
        }

        foreach ($attributes as $name => $value) {
            $request->attributes->set($name, $value);
        }

        $event = new ControllerEvent(
            $this->createMock(HttpKernelInterface::class),
            static fn (): null => null,
            $request,
            $main ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST,
        );

        (new AdminRouteAuthorizationListener(
            $checker,
            self::DECLARED,
            $excludedRoutes,
            $resolver,
            $liveComponentResolver,
            $excludedLiveComponents,
            $denyUnprotected,
        ))->onKernelController($event);
    }
}
