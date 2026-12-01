<?php

namespace ControleOnline\Tests\Service;

require_once dirname(__DIR__, 2) . '/src/Entity/People.php';
require_once dirname(__DIR__, 2) . '/src/Entity/PeopleDomain.php';
require_once dirname(__DIR__, 2) . '/src/Entity/PeopleLink.php';
require_once dirname(__DIR__, 2) . '/src/Service/PeopleRoleService.php';
require_once dirname(__DIR__, 3) . '/common/src/Service/DomainService.php';

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class PeopleRoleServiceTest extends TestCase
{
    public function testGrantedRolesRequireValidCommercialChain(): void
    {
        $person = $this->createPeople(10);
        $company = $this->createPeople(20);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            10 => [$this->createLink($company, $person, 'employee')],
            20 => [$this->createLink($mainCompany, $company, 'client')],
            99 => [],
        ], $mainCompany);

        self::assertSame(['ROLE_EMPLOYEE'], $service->getGrantedRoles($person));
        self::assertSame([20], $this->extractIds($service->getAccessibleCompaniesForPeople($person)));
        self::assertSame(['client', 'employee'], $this->sortValues($service->getCompanyPermissions($company, $person)));
    }

    public function testSalesmanRemainsExplicitRole(): void
    {
        $person = $this->createPeople(11);
        $company = $this->createPeople(21);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            11 => [$this->createLink($company, $person, 'salesman')],
            21 => [$this->createLink($mainCompany, $company, 'client')],
            99 => [],
        ], $mainCompany);

        self::assertSame(['ROLE_SALESMAN'], $service->getGrantedRoles($person));
        self::assertFalse(in_array('ROLE_EMPLOYEE', $service->getGrantedRoles($person), true));
    }

    public function testCourierRemainsExplicitRole(): void
    {
        $person = $this->createPeople(15);
        $company = $this->createPeople(25);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            15 => [$this->createLink($company, $person, 'courier')],
            25 => [$this->createLink($mainCompany, $company, 'client')],
            99 => [],
        ], $mainCompany);

        self::assertSame(['ROLE_COURIER'], $service->getGrantedRoles($person));
        self::assertFalse(in_array('ROLE_EMPLOYEE', $service->getGrantedRoles($person), true));
        self::assertContains('courier', $service->getCompanyPermissions($company, $person));
    }

    public function testMainCompanyOwnerGetsSuperRole(): void
    {
        $person = $this->createPeople(12);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            12 => [$this->createLink($mainCompany, $person, 'owner')],
            99 => [],
        ], $mainCompany);

        self::assertSame(['ROLE_OWNER', 'ROLE_SUPER'], $this->sortValues($service->getGrantedRoles($person)));
        self::assertSame(['owner', 'super'], $this->sortValues($service->getCompanyPermissions($mainCompany, $person)));
    }

    public function testMainCompanyManagerGetsSuperRole(): void
    {
        $person = $this->createPeople(16);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            16 => [$this->createLink($mainCompany, $person, 'manager')],
            99 => [],
        ], $mainCompany);

        self::assertSame(['ROLE_MANAGER', 'ROLE_SUPER'], $this->sortValues($service->getGrantedRoles($person)));
        self::assertSame(['manager', 'super'], $this->sortValues($service->getCompanyPermissions($mainCompany, $person)));
    }

    public function testMainCompanyAdministratorCanAdministerEveryCompany(): void
    {
        $person = $this->createPeople(17);
        $company = $this->createPeople(27);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            17 => [$this->createLink($mainCompany, $person, 'manager')],
            27 => [$this->createLink($mainCompany, $company, 'client')],
            99 => [],
        ], $mainCompany);

        self::assertSame(['client', 'super'], $this->sortValues($service->getCompanyPermissions($company, $person)));
        self::assertTrue($service->canAdministerCompany($company, $person));
    }

    public function testOnlyOwnerAndManagerAreTenantAdministrators(): void
    {
        self::assertSame(['owner', 'manager'], PeopleLink::ADMIN_LINK);
        self::assertNotContains('director', PeopleLink::ADMIN_LINK);
        self::assertNotContains('employee', PeopleLink::ADMIN_LINK);
    }

    public function testCompanyWithoutCommercialChainDoesNotGrantOperationalRole(): void
    {
        $person = $this->createPeople(13);
        $company = $this->createPeople(23);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            13 => [$this->createLink($company, $person, 'owner')],
            23 => [],
            99 => [],
        ], $mainCompany);

        self::assertSame([], $service->getGrantedRoles($person));
        self::assertSame([], $service->getAccessibleCompaniesForPeople($person));
        self::assertSame(['guest'], $service->getCompanyPermissions($company, $person));
    }

    public function testDirectLinksRemainAvailableForCompanySelectorOutsideCurrentDomainChain(): void
    {
        $person = $this->createPeople(14);
        $company = $this->createPeople(24);
        $mainCompany = $this->createPeople(99);

        $service = $this->buildService([
            14 => [$this->createLink($company, $person, 'employee')],
            24 => [],
            99 => [],
        ], $mainCompany);

        self::assertCount(1, $service->getDirectLinksForPeople($person, PeopleLink::HUMAN_LINK));
        self::assertSame([], $service->getAccessibleCompaniesForPeople($person));
    }

    /** A worker switches domain between jobs: the main company and the access caches follow it. */
    public function testMainCompanyAndAccessFollowTheCurrentDomain(): void
    {
        $person = $this->createPeople(16);
        $company = $this->createPeople(26);
        $platform = $this->createPeople(1);
        $other = $this->createPeople(105);
        $domain = 'admin.example.com';

        $service = $this->buildService([
            16 => [$this->createLink($company, $person, 'owner')],
            26 => [$this->createLink($platform, $company, 'client')],
            1 => [],
            105 => [],
        ], function () use (&$domain, $platform, $other): People {
            return $domain === 'manager.example.com' ? $platform : $other;
        }, function () use (&$domain): string {
            return $domain;
        });

        self::assertSame(105, $service->getMainCompany()->getId());
        self::assertSame([], $service->getAccessibleCompaniesForPeople($person));

        $domain = 'manager.example.com';
        self::assertSame(1, $service->getMainCompany()->getId());
        self::assertSame([26], $this->extractIds($service->getAccessibleCompaniesForPeople($person)));
    }

    private function buildService(array $linksByPeopleId, People|\Closure $mainCompany, ?\Closure $domain = null): PeopleRoleService
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository
            ->method('findBy')
            ->willReturnCallback(function (array $criteria) use ($linksByPeopleId): array {
                $people = $criteria['people'] ?? null;

                if (!$people instanceof People) {
                    return [];
                }

                return $linksByPeopleId[(int) $people->getId()] ?? [];
            });

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager
            ->method('getRepository')
            ->with(PeopleLink::class)
            ->willReturn($repository);

        $security = $this->createMock(TokenStorageInterface::class);

        $peopleDomain = $this->createMock(PeopleDomain::class);
        if ($mainCompany instanceof People) {
            $peopleDomain->method('getPeople')->willReturn($mainCompany);
        }

        $domainService = $this->createMock(DomainService::class);
        if ($mainCompany instanceof \Closure) {
            $domainService->method('getPeopleDomain')->willReturnCallback(function () use ($mainCompany): PeopleDomain {
                $peopleDomain = $this->createMock(PeopleDomain::class);
                $peopleDomain->method('getPeople')->willReturn($mainCompany());

                return $peopleDomain;
            });
        } else {
            $domainService->method('getPeopleDomain')->willReturn($peopleDomain);
        }
        if ($domain !== null) {
            $domainService->method('getDomain')->willReturnCallback($domain);
        }

        return new PeopleRoleService($manager, $security, $domainService);
    }

    private function createPeople(int $id, bool $enabled = true): People
    {
        $people = $this->createMock(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getEnabled')->willReturn($enabled);

        return $people;
    }

    private function createLink(People $company, People $people, string $linkType, bool $enabled = true): PeopleLink
    {
        $link = new PeopleLink();
        $link->setCompany($company);
        $link->setPeople($people);
        $link->setLinkType($linkType);
        $link->setEnabled($enabled);

        return $link;
    }

    private function extractIds(array $companies): array
    {
        return array_map(
            static fn(People $company): int => (int) $company->getId(),
            $companies
        );
    }

    private function sortValues(array $values): array
    {
        sort($values);

        return $values;
    }
}
