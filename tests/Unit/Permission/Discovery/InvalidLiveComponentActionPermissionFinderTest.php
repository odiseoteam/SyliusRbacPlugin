<?php

declare(strict_types=1);

namespace Tests\Odiseo\SyliusRbacPlugin\Unit\Permission\Discovery;

use Odiseo\SyliusRbacPlugin\Permission\Discovery\InvalidLiveComponentActionPermissionFinder;
use Odiseo\SyliusRbacPlugin\Permission\PermissionDefinition;
use Odiseo\SyliusRbacPlugin\Permission\PermissionIdentifier;
use Odiseo\SyliusRbacPlugin\Permission\PermissionRegistry;
use PHPUnit\Framework\TestCase;

final class InvalidLiveComponentActionPermissionFinderTest extends TestCase
{
    public function testItAcceptsValidLiveActionsDefaultGetAndOmittedMappings(): void
    {
        $registry = new PermissionRegistry([
            new PermissionDefinition(PermissionIdentifier::fromString('sylius.taxon.index')),
            new PermissionDefinition(PermissionIdentifier::fromString('sylius.taxon.update')),
        ]);

        $finder = new InvalidLiveComponentActionPermissionFinder(
            [
                'sylius_admin:taxon:tree' => ['moveUp', 'moveDown'],
                'sylius_admin:taxon:form' => ['save'],
            ],
            [
                'sylius_admin:taxon:tree' => [
                    'get' => 'sylius.taxon.index',
                    'moveUp' => 'sylius.taxon.update',
                ],
            ],
        );

        self::assertSame([], $finder->find($registry));
    }

    public function testItDiagnosesDeclaredActionTyposOnKnownAdminLiveComponents(): void
    {
        $registry = new PermissionRegistry([
            new PermissionDefinition(PermissionIdentifier::fromString('sylius.taxon.update')),
        ]);

        $finder = new InvalidLiveComponentActionPermissionFinder(
            ['sylius_admin:taxon:tree' => ['moveUp', 'moveDown']],
            ['sylius_admin:taxon:tree' => ['moveup' => 'sylius.taxon.update']],
        );

        $issues = $finder->find($registry);

        self::assertCount(1, $issues);
        self::assertSame('sylius_admin:taxon:tree', $issues[0]['component']);
        self::assertSame('moveup', $issues[0]['action']);
        self::assertSame('sylius.taxon.update', $issues[0]['permission']);
        self::assertStringContainsString('not a #[LiveAction]', $issues[0]['reason']);
    }

    public function testItDiagnosesPermissionsAbsentFromTheRegistryAndMalformedIdentifiers(): void
    {
        $registry = new PermissionRegistry([
            new PermissionDefinition(PermissionIdentifier::fromString('sylius.taxon.index')),
        ]);

        $finder = new InvalidLiveComponentActionPermissionFinder(
            ['sylius_admin:taxon:tree' => ['moveUp', 'moveDown']],
            [
                'sylius_admin:taxon:tree' => [
                    'moveUp' => 'sylius.taxon.nonexistent',
                    'moveDown' => 'not_a_valid_identifier',
                ],
            ],
        );

        $issues = $finder->find($registry);

        self::assertCount(2, $issues);
        self::assertStringContainsString('not in the permission registry', $issues[0]['reason']);
        self::assertStringContainsString('not a valid permission identifier', $issues[1]['reason']);
    }

    public function testItDoesNotFlagActionNamesForUnknownComponentsButStillChecksTheirPermissions(): void
    {
        $registry = new PermissionRegistry([
            new PermissionDefinition(PermissionIdentifier::fromString('app.supplier.update')),
        ]);

        $finder = new InvalidLiveComponentActionPermissionFinder(
            ['sylius_admin:taxon:tree' => ['moveUp']],
            [
                'app_admin:supplier:panel' => [
                    'archive' => 'app.supplier.update',
                    'purge' => 'app.supplier.missing',
                ],
            ],
        );

        $issues = $finder->find($registry);

        self::assertCount(1, $issues);
        self::assertSame('app_admin:supplier:panel', $issues[0]['component']);
        self::assertSame('purge', $issues[0]['action']);
        self::assertStringContainsString('not in the permission registry', $issues[0]['reason']);
    }
}
