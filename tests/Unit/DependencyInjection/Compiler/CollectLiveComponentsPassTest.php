<?php

declare(strict_types=1);

namespace Tests\Odiseo\SyliusRbacPlugin\Unit\DependencyInjection\Compiler;

use Odiseo\SyliusRbacPlugin\DependencyInjection\Compiler\CollectLiveComponentsPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\UX\LiveComponent\Attribute\LiveAction;

final class CollectLiveComponentsPassTest extends TestCase
{
    public function testItCollectsTheKeyOfEveryTaggedLiveComponent(): void
    {
        $container = new ContainerBuilder();
        $container->register('sylius_admin.twig.component.taxon.form', \stdClass::class)
            ->addTag('sylius.live_component.admin', ['key' => 'sylius_admin:taxon:form']);
        $container->register('sylius_admin.twig.component.taxon.tree', \stdClass::class)
            ->addTag('sylius.live_component.admin', ['key' => 'sylius_admin:taxon:tree']);

        (new CollectLiveComponentsPass())->process($container);

        self::assertSame(
            ['sylius_admin:taxon:form', 'sylius_admin:taxon:tree'],
            $container->getParameter('odiseo_rbac.live_components'),
        );
    }

    public function testItStaysQuietWhenNothingIsTagged(): void
    {
        $container = new ContainerBuilder();

        (new CollectLiveComponentsPass())->process($container);

        self::assertSame([], $container->getParameter('odiseo_rbac.live_components'));
    }

    /** A tag without a `key` names nothing this plugin could check a permission against. */
    public function testItIgnoresATagWithNoKey(): void
    {
        $container = new ContainerBuilder();
        $container->register('some_service', \stdClass::class)
            ->addTag('sylius.live_component.admin');

        (new CollectLiveComponentsPass())->process($container);

        self::assertSame([], $container->getParameter('odiseo_rbac.live_components'));
        self::assertSame([], $container->getParameter('odiseo_rbac.live_component_actions'));
    }

    public function testItCollectsPublicLiveActionMethodsWithoutBootingServices(): void
    {
        $component = new class(false) {
            public function __construct(bool $boot = true)
            {
                if ($boot) {
                    throw new \LogicException('Component service must not be booted during compilation.');
                }
            }

            #[LiveAction]
            public function moveUp(): void
            {
            }

            #[LiveAction]
            public function moveDown(): void
            {
            }

            public function helperMethod(): void
            {
            }

            #[LiveAction]
            protected function hiddenAction(): void
            {
            }
        };

        $container = new ContainerBuilder();
        $container->setParameter('taxon_tree.class', $component::class);
        $container->register('taxon_tree_parent', '%taxon_tree.class%')->setAbstract(true);
        $container->setDefinition(
            'sylius_admin.twig.component.taxon.tree',
            (new ChildDefinition('taxon_tree_parent'))
                ->addTag('sylius.live_component.admin', ['key' => 'sylius_admin:taxon:tree']),
        );
        $container->register('sylius_admin.twig.component.taxon.form', \stdClass::class)
            ->addTag('sylius.live_component.admin', ['key' => 'sylius_admin:taxon:form']);

        (new CollectLiveComponentsPass())->process($container);

        self::assertSame(
            [
                'sylius_admin:taxon:tree' => ['moveUp', 'moveDown'],
                'sylius_admin:taxon:form' => [],
            ],
            $container->getParameter('odiseo_rbac.live_component_actions'),
        );
    }

    public function testItSkipsActionCollectionWhenServiceClassCannotBeReflected(): void
    {
        $container = new ContainerBuilder();
        $container->register('app.missing_component', 'App\\Missing\\LiveComponent')
            ->addTag('sylius.live_component.admin', ['key' => 'app_admin:missing']);

        (new CollectLiveComponentsPass())->process($container);

        self::assertSame(['app_admin:missing'], $container->getParameter('odiseo_rbac.live_components'));
        self::assertSame([], $container->getParameter('odiseo_rbac.live_component_actions'));
    }
}
