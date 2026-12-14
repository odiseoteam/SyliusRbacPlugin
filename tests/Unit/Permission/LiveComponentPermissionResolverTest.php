<?php

declare(strict_types=1);

namespace Tests\Odiseo\SyliusRbacPlugin\Unit\Permission;

use Odiseo\SyliusRbacPlugin\Permission\LiveComponentPermissionResolver;
use PHPUnit\Framework\TestCase;

final class LiveComponentPermissionResolverTest extends TestCase
{
    public function testItResolvesAMappedComponentRegardlessOfAction(): void
    {
        $resolver = new LiveComponentPermissionResolver(['sylius_admin:taxon:form' => 'sylius.taxon.update']);

        self::assertSame('sylius.taxon.update', $resolver->resolve('sylius_admin:taxon:form', 'get'));
        self::assertSame('sylius.taxon.update', $resolver->resolve('sylius_admin:taxon:form', 'generateTaxonSlug'));
    }

    public function testItGivesUpOnAnUnmappedComponent(): void
    {
        $resolver = new LiveComponentPermissionResolver(['sylius_admin:taxon:form' => 'sylius.taxon.update']);

        self::assertNull($resolver->resolve('acme_plugin:widget:form', 'get'));
    }

    /**
     * `TreeComponent::moveUp()`/`moveDown()` reorder taxons for real; its default action only
     * renders the tree. One fixed permission would either block browsing or allow reordering to
     * anyone who can merely view it.
     */
    public function testTaxonTreeRequiresIndexToBrowseAndUpdateToReorder(): void
    {
        $resolver = new LiveComponentPermissionResolver();

        self::assertSame('sylius.taxon.index', $resolver->resolve('sylius_admin:taxon:tree', 'get'));
        self::assertSame('sylius.taxon.update', $resolver->resolve('sylius_admin:taxon:tree', 'moveUp'));
        self::assertSame('sylius.taxon.update', $resolver->resolve('sylius_admin:taxon:tree', 'moveDown'));
    }

    public function testItResolvesExactCaseSensitiveActionPermissions(): void
    {
        $resolver = new LiveComponentPermissionResolver([], [
            'app_admin:widget:panel' => [
                'get' => 'app.widget.index',
                'archive' => 'app.widget.archive',
                'move-up' => 'app.widget.reorder',
                'moveUp' => 'app.widget.move_up',
            ],
        ]);

        self::assertSame('app.widget.index', $resolver->resolve('app_admin:widget:panel', 'get'));
        self::assertSame('app.widget.archive', $resolver->resolve('app_admin:widget:panel', 'archive'));
        self::assertSame('app.widget.reorder', $resolver->resolve('app_admin:widget:panel', 'move-up'));
        self::assertSame('app.widget.move_up', $resolver->resolve('app_admin:widget:panel', 'moveUp'));
        self::assertNull($resolver->resolve('app_admin:widget:panel', 'GET'));
        self::assertNull($resolver->resolve('app_admin:widget:panel', 'Archive'));
        self::assertNull($resolver->resolve('app_admin:widget:panel', 'moveup'));
    }

    public function testExactActionTakesPrecedenceOverTaxonTreeRuleAndLegacyComponentMapping(): void
    {
        $resolver = new LiveComponentPermissionResolver(
            [
                'app_admin:widget:panel' => 'app.widget.update',
                'sylius_admin:taxon:tree' => 'app.taxon.fallback',
            ],
            [
                'sylius_admin:taxon:tree' => [
                    'moveUp' => 'app.taxon.reorder',
                ],
                'app_admin:widget:panel' => [
                    'delete' => 'app.widget.delete',
                ],
            ],
        );

        self::assertSame('app.taxon.reorder', $resolver->resolve('sylius_admin:taxon:tree', 'moveUp'));
        self::assertSame('sylius.taxon.index', $resolver->resolve('sylius_admin:taxon:tree', 'get'));
        self::assertSame('sylius.taxon.update', $resolver->resolve('sylius_admin:taxon:tree', 'moveDown'));
        self::assertSame('app.widget.delete', $resolver->resolve('app_admin:widget:panel', 'delete'));
        self::assertSame('app.widget.update', $resolver->resolve('app_admin:widget:panel', 'get'));
        self::assertSame('app.widget.update', $resolver->resolve('app_admin:widget:panel', 'Delete'));
        self::assertNull($resolver->resolve('app_admin:unmapped:panel', 'get'));
    }

    public function testActionOnlyComponentReturnsNullForUnmappedActions(): void
    {
        $resolver = new LiveComponentPermissionResolver([], [
            'app_admin:widget:panel' => [
                'archive' => 'app.widget.archive',
            ],
        ]);

        self::assertSame('app.widget.archive', $resolver->resolve('app_admin:widget:panel', 'archive'));
        self::assertNull($resolver->resolve('app_admin:widget:panel', 'get'));
        self::assertNull($resolver->resolve('app_admin:widget:panel', 'delete'));
    }
}
