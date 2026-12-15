<?php

declare(strict_types=1);

namespace Odiseo\SyliusRbacPlugin\Command;

use Odiseo\SyliusRbacPlugin\Entity\AdministrationRoleAwareInterface;
use Odiseo\SyliusRbacPlugin\Permission\EntityAutocompletePermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Permission\Exception\InvalidPermissionSyntaxException;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolver;
use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Permission\PermissionIdentifier;
use Odiseo\SyliusRbacPlugin\Permission\PermissionPattern;
use Odiseo\SyliusRbacPlugin\Permission\RoutePermissionMapInterface;
use Odiseo\SyliusRbacPlugin\Security\Api\ApiOperationPermissionResolverInterface;
use Odiseo\SyliusRbacPlugin\Security\EffectivePermissionsProviderInterface;
use Odiseo\SyliusRbacPlugin\Security\Scope\ScopeResolverInterface;
use Odiseo\SyliusRbacPlugin\Security\Scope\UnrestrictedScopeResolver;
use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/** @internal */
final readonly class AdministratorPermissionDiagnostic
{
    private const DEFAULT_LIVE_COMPONENT_ACTION = 'get';

    /**
     * @param RepositoryInterface<AdminUserInterface> $adminUserRepository
     * @param list<string> $excludedLiveComponents
     * @param array<string, string> $declaredRoutePermissions
     */
    public function __construct(
        private RepositoryInterface $adminUserRepository,
        private EffectivePermissionsProviderInterface $effectivePermissionsProvider,
        private LiveComponentPermissionResolverInterface $liveComponentResolver,
        private ScopeResolverInterface $scopeResolver,
        private RoutePermissionMapInterface $routeMap,
        private RouterInterface $router,
        private array $excludedLiveComponents,
        private ApiOperationPermissionResolverInterface $apiOperationResolver,
        private array $declaredRoutePermissions,
        private string $apiRoutePrefix,
        private string $adminPathName,
    ) {
    }

    public function describe(
        SymfonyStyle $io,
        string $administratorName,
        ?string $route,
        ?string $permissionOption,
        ?string $componentOption,
        ?string $actionOption,
        bool $hasListingOptions,
    ): int {
        if ('' === trim($administratorName)) {
            $io->error('Option --administrator cannot be empty.');

            return Command::FAILURE;
        }

        if ($hasListingOptions) {
            $io->error('Options --subject and --strict cannot be combined with --administrator.');

            return Command::FAILURE;
        }

        if (null !== $actionOption && null === $componentOption) {
            $io->error('Option --action requires --component.');

            return Command::FAILURE;
        }

        if (null !== $actionOption && '' === trim($actionOption)) {
            $io->error('Option --action cannot be empty.');

            return Command::FAILURE;
        }

        if (null !== $permissionOption && '' === trim($permissionOption)) {
            $io->error('Option --permission cannot be empty.');

            return Command::FAILURE;
        }

        if (null !== $componentOption && '' === trim($componentOption)) {
            $io->error('Option --component cannot be empty.');

            return Command::FAILURE;
        }

        $targetCount = (null !== $route ? 1 : 0) + (null !== $permissionOption ? 1 : 0) + (null !== $componentOption ? 1 : 0);

        if ($targetCount > 1) {
            $io->error('Specify at most one target: positional route, --permission, or --component.');

            return Command::FAILURE;
        }

        $administrator = $this->findAdministrator($administratorName);

        if (null === $administrator) {
            $io->error(sprintf('No administrator found with username or email "%s".', OutputFormatter::escape($administratorName)));

            return Command::FAILURE;
        }

        if (!$administrator instanceof AdministrationRoleAwareInterface) {
            $io->error('The administrator does not expose RBAC roles.');

            return Command::FAILURE;
        }

        $io->title(sprintf('Administrator RBAC diagnostic: "%s"', OutputFormatter::escape($administratorName)));
        $io->note('CLI RBAC diagnostic only: evaluates assigned roles and RBAC permission patterns, not a full HTTP access check, account status, or authentication result.');

        if (0 === $targetCount) {
            return $this->renderAdministratorSummary($io, $administrator);
        }

        $this->renderAssignedRolesLine($io, $administrator);

        if (null !== $permissionOption) {
            $io->text(sprintf('Target: permission "%s"', OutputFormatter::escape($permissionOption)));

            return $this->evaluatePermissionString($io, $administrator, $permissionOption);
        }

        if (null !== $route) {
            return $this->diagnoseAdministratorRoute($io, $administrator, $route);
        }

        return $this->diagnoseAdministratorComponent(
            $io,
            $administrator,
            (string) $componentOption,
            $actionOption ?? self::DEFAULT_LIVE_COMPONENT_ACTION,
        );
    }

    private function findAdministrator(string $name): ?object
    {
        return $this->adminUserRepository->findOneBy(['username' => $name])
            ?? $this->adminUserRepository->findOneBy(['email' => $name]);
    }

    private function renderAdministratorSummary(SymfonyStyle $io, AdministrationRoleAwareInterface $administrator): int
    {
        $roleRows = [];

        foreach ($administrator->getAdministrationRoles() as $role) {
            $patterns = array_map(
                static fn (PermissionPattern $pattern): string => $pattern->toString(),
                $role->getPermissionPatterns(),
            );
            $roleRows[] = [$role->getCode(), [] === $patterns ? '<fg=gray>none</>' : implode(', ', $patterns)];
        }

        $io->section('Assigned roles');

        if ([] === $roleRows) {
            $io->warning('No administration roles assigned.');
        } else {
            $io->table(['Role', 'Permission patterns'], $roleRows);
        }

        $effective = $this->effectivePermissionsProvider->forAdministrator($administrator);
        $effectivePatterns = $effective->toStrings();

        $io->section('Effective permission patterns');

        if ([] === $effectivePatterns) {
            $io->text('None.');
        } else {
            $io->listing($effectivePatterns);
        }

        if ($this->hasCustomScopeResolver()) {
            $io->note('A custom scope resolver is configured; runtime access may also depend on subject context.');
        }

        return Command::SUCCESS;
    }

    private function renderAssignedRolesLine(SymfonyStyle $io, AdministrationRoleAwareInterface $administrator): void
    {
        $roleCodes = [];

        foreach ($administrator->getAdministrationRoles() as $role) {
            $roleCodes[] = $role->getCode();
        }

        $io->text(sprintf(
            'Assigned roles: %s',
            [] === $roleCodes ? '<fg=gray>none</>' : implode(', ', $roleCodes),
        ));
    }

    private function diagnoseAdministratorRoute(
        SymfonyStyle $io,
        AdministrationRoleAwareInterface $administrator,
        string $route,
    ): int {
        $definition = $this->router->getRouteCollection()->get($route);
        if (null === $definition) {
            $io->error(sprintf('Route "%s" does not exist.', OutputFormatter::escape($route)));

            return Command::FAILURE;
        }

        $io->text(sprintf('Target: route "%s"', OutputFormatter::escape($route)));

        $isAdminApi = $this->isAdminApiPath($definition->getPath());
        $isHtmlAdmin = str_starts_with($definition->getPath(), '/' . $this->adminPathName);

        if (!$isAdminApi && !$isHtmlAdmin) {
            $io->text('Resolved permission: none (outside admin listener scope)');
            $io->note('The admin route listeners do not enforce permissions here. Controller checks may still apply.');

            return Command::SUCCESS;
        }

        if ($this->routeMap->isExcluded($route)) {
            $io->text('Resolved permission: none (excluded route)');
            $io->note('This route is excluded from the admin listeners. Controller permission checks may still apply.');

            return Command::SUCCESS;
        }

        if ($isHtmlAdmin && LiveComponentPermissionResolverInterface::ROUTE === $route) {
            $io->text('Resolved permission: lookup context required (shared live component route)');
            $io->warning('This route is shared by all live components. Re-run with --component=<name> (and optional --action=<name>) to diagnose a specific component.');

            return Command::SUCCESS;
        }

        if ($isHtmlAdmin && EntityAutocompletePermissionResolverInterface::ROUTE === $route) {
            $io->text('Resolved permission: lookup context required (shared entity autocomplete route)');
            $io->warning('This route is shared by entity autocomplete fields and requires request/alias lookup context that cannot be resolved from the route name alone.');

            return Command::SUCCESS;
        }

        $permission = $this->resolveRoutePermission($route, $definition, $isAdminApi);
        $options = $definition->getDefault('_sylius');
        $controllerChecksPermission = is_array($options) && false !== ($options['permission'] ?? false);

        if (null === $permission) {
            $io->text('Resolved permission: none (unmapped route)');
            $io->warning($controllerChecksPermission
                ? 'The controller permission could not be resolved from route metadata. Controller checks may still apply.'
                : 'No permission could be resolved from the admin route metadata.');

            return Command::SUCCESS;
        }

        if ($controllerChecksPermission && isset($this->declaredRoutePermissions[$route])) {
            $io->note('The result covers the route declaration only. The controller permission was not evaluated.');

            return $this->evaluatePermissionString($io, $administrator, $permission, 'Route declaration decision');
        }

        return $this->evaluatePermissionString($io, $administrator, $permission);
    }

    private function isAdminApiPath(string $path): bool
    {
        return str_starts_with($path, rtrim($this->apiRoutePrefix, '/') . '/' . $this->adminPathName . '/');
    }

    private function resolveRoutePermission(string $name, Route $route, bool $isAdminApi): ?string
    {
        if (!$isAdminApi) {
            return $this->routeMap->permissionFor($name);
        }

        if (isset($this->declaredRoutePermissions[$name])) {
            return $this->declaredRoutePermissions[$name];
        }

        $resourceClass = $route->getDefault('_api_resource_class');
        $operationName = $route->getDefault('_api_operation_name');

        return is_string($resourceClass) && is_string($operationName)
            ? $this->apiOperationResolver->resolve($resourceClass, $operationName)
            : null;
    }

    private function diagnoseAdministratorComponent(
        SymfonyStyle $io,
        AdministrationRoleAwareInterface $administrator,
        string $component,
        string $action,
    ): int {
        $io->text(sprintf('Target: live component "%s" (action: "%s")', OutputFormatter::escape($component), OutputFormatter::escape($action)));

        if ($this->routeMap->isExcluded(LiveComponentPermissionResolverInterface::ROUTE) || in_array($component, $this->excludedLiveComponents, true)) {
            $io->text('Resolved permission: none (excluded live component)');
            $io->note('An RBAC exclusion applies to the live component or its route.');

            return Command::SUCCESS;
        }

        if ('_batch' === $action || !$this->liveComponentResolver instanceof LiveComponentPermissionResolver) {
            $io->warning('Resolved permission: lookup context required (batch or custom live component resolver).');

            return Command::SUCCESS;
        }

        $permission = $this->liveComponentResolver->resolve($component, $action);

        if (null === $permission) {
            $io->text('Resolved permission: none (unmapped live component)');
            $io->warning('No RBAC permission is mapped for this live component/action. Runtime authorization denies unmapped live components.');

            return Command::SUCCESS;
        }

        return $this->evaluatePermissionString($io, $administrator, $permission);
    }

    private function evaluatePermissionString(
        SymfonyStyle $io,
        AdministrationRoleAwareInterface $administrator,
        string $permission,
        string $decisionLabel = 'RBAC decision',
    ): int {
        try {
            $identifier = PermissionIdentifier::fromString($permission);
        } catch (InvalidPermissionSyntaxException $exception) {
            $io->error(OutputFormatter::escape($exception->getMessage()));

            return Command::FAILURE;
        }

        $io->text(sprintf('Resolved permission: <info>%s</info>', $identifier->toString()));

        $allowedByRole = $this->effectivePermissionsProvider->forAdministrator($administrator)->allows($identifier);

        $matchRows = [];

        foreach ($administrator->getAdministrationRoles() as $role) {
            $matched = [];

            foreach ($role->getPermissionPatterns() as $pattern) {
                if ($pattern->matches($identifier)) {
                    $matched[] = $pattern->hasWildcard()
                        ? sprintf('%s (wildcard)', $pattern->toString())
                        : sprintf('%s (exact)', $pattern->toString());
                }
            }

            if ([] !== $matched) {
                $matchRows[] = [$role->getCode(), implode(', ', $matched)];
            }
        }

        if ([] !== $matchRows) {
            $io->section('Matching patterns by role');
            $io->table(['Role', 'Matching patterns'], $matchRows);
        }

        if ($allowedByRole !== ([] !== $matchRows)) {
            $io->note('The effective permission provider differs from the patterns directly assigned through roles.');
        }

        if (!$allowedByRole) {
            $io->warning($decisionLabel . ': denied (the effective permission provider does not grant this permission).');

            return Command::SUCCESS;
        }

        if ($this->hasCustomScopeResolver()) {
            $io->warning($decisionLabel . ': context needed (a matching role grants this permission, but a custom scope resolver is configured and requires runtime subject context; the resolver was not called).');

            return Command::SUCCESS;
        }

        $io->success($decisionLabel . ': granted.');

        return Command::SUCCESS;
    }

    private function hasCustomScopeResolver(): bool
    {
        return !$this->scopeResolver instanceof UnrestrictedScopeResolver;
    }
}
