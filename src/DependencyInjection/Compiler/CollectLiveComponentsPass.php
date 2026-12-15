<?php

declare(strict_types=1);

namespace Odiseo\SyliusRbacPlugin\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\UX\LiveComponent\Attribute\LiveAction;

/**
 * Collects every admin live component name Sylius (or a plugin) registered, along with the
 * `#[LiveAction]` methods each component declares.
 *
 * `sylius.live_component.admin` is Sylius' own tag for these, carrying the component's name
 * under `key` — the same string `{_live_component}` resolves to at runtime. Reading it here
 * rather than hand-listing components is what lets a plugin's own live component show up in
 * `odiseo:rbac:debug` without this plugin knowing it exists, and inspecting `#[LiveAction]` via
 * reflection avoids booting component services just to validate `live_component_action_permissions`.
 */
final class CollectLiveComponentsPass implements CompilerPassInterface
{
    private const TAG = 'sylius.live_component.admin';

    public function process(ContainerBuilder $container): void
    {
        $components = [];
        $componentActions = [];

        foreach ($container->findTaggedServiceIds(self::TAG) as $serviceId => $tags) {
            $actions = $this->collectLiveActions($container, $serviceId);

            foreach ($tags as $attributes) {
                if (isset($attributes['key']) && is_string($attributes['key'])) {
                    $key = $attributes['key'];
                    $components[] = $key;

                    if (null !== $actions) {
                        $componentActions[$key] = array_values(array_unique([
                            ...($componentActions[$key] ?? []),
                            ...$actions,
                        ]));
                    }
                }
            }
        }

        $container->setParameter('odiseo_rbac.live_components', array_values(array_unique($components)));
        $container->setParameter('odiseo_rbac.live_component_actions', $componentActions);
    }

    /** @return list<string>|null null when the service has no reflectable class */
    private function collectLiveActions(ContainerBuilder $container, string $serviceId): ?array
    {
        if (!$container->hasDefinition($serviceId)) {
            return null;
        }

        $definition = $container->getDefinition($serviceId);
        $class = $definition->getClass();
        // Symfony resolves inherited definitions after this pass has collected the tags.
        $parents = [];
        while (null === $class && $definition instanceof ChildDefinition) {
            $parent = $definition->getParent();
            if (isset($parents[$parent]) || !$container->hasDefinition($parent)) {
                return null;
            }

            $parents[$parent] = true;
            $definition = $container->getDefinition($parent);
            $class = $definition->getClass();
        }

        if (!is_string($class) || '' === $class) {
            return null;
        }

        $resolvedClass = $container->getParameterBag()->resolveValue($class);

        if (!is_string($resolvedClass) || '' === $resolvedClass) {
            return null;
        }

        $reflection = $container->getReflectionClass($resolvedClass, false);

        if (null === $reflection) {
            return null;
        }

        $actions = [];

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ([] !== $method->getAttributes(LiveAction::class, \ReflectionAttribute::IS_INSTANCEOF)) {
                $actions[] = $method->getName();
            }
        }

        return $actions;
    }
}
