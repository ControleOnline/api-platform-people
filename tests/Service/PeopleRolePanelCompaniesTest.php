<?php

namespace ControleOnline\Tests\Service;

require_once dirname(__DIR__, 2) . '/src/Service/PeopleRoleService.php';

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleDomain;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Service\DomainService;
use ControleOnline\Service\PeopleRoleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** Super admin scope of the MCP read tools: the whole commercial chain, companies only (app-community#1778). */
class PeopleRolePanelCompaniesTest extends TestCase
{
    public function testWholeChainOfCompaniesMainFirst(): void
    {
        $main = $this->people(1, 'J');
        $gyros = $this->people(3, 'J');
        $franchise = $this->people(30, 'J');
        $consumer = $this->people(500, 'F');
        $disabled = $this->people(40, 'J', false);
        $children = [
            1 => [$this->link($main, $gyros, 'client'), $this->link($main, $disabled, 'client'), $this->link($main, $this->people(7, 'J'), 'employee')],
            3 => [$this->link($gyros, $franchise, 'franchisee'), $this->link($gyros, $consumer, 'client'), $this->link($gyros, $main, 'provider')],
            30 => [],
        ];

        $ids = array_map(static fn (People $p): int => $p->getId(), $this->service($children, $main)->getPanelCompanies());

        self::assertSame([1, 3, 30], $ids);
    }

    public function testLimit(): void
    {
        $main = $this->people(1, 'J');
        $children = [1 => [$this->link($main, $this->people(2, 'J'), 'client'), $this->link($main, $this->people(3, 'J'), 'client')]];

        self::assertCount(2, $this->service($children, $main)->getPanelCompanies(2));
    }

    private function service(array $childrenByCompany, People $main): PeopleRoleService
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(static function (array $criteria) use ($childrenByCompany): array {
            $out = [];
            foreach ((array) ($criteria['company'] ?? []) as $company) {
                foreach ($childrenByCompany[$company->getId()] ?? [] as $link) {
                    if (in_array($link->getLinkType(), (array) $criteria['linkType'], true)) {
                        $out[] = $link;
                    }
                }
            }

            return $out;
        });
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $domain = $this->createStub(PeopleDomain::class);
        $domain->method('getPeople')->willReturn($main);
        $domainService = $this->createStub(DomainService::class);
        $domainService->method('getPeopleDomain')->willReturn($domain);

        return new PeopleRoleService($manager, $this->createStub(TokenStorageInterface::class), $domainService);
    }

    private function people(int $id, string $type, bool $enabled = true): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getPeopleType')->willReturn($type);
        $people->method('getEnabled')->willReturn($enabled);

        return $people;
    }

    private function link(People $company, People $people, string $type): PeopleLink
    {
        $link = $this->createStub(PeopleLink::class);
        $link->method('getCompany')->willReturn($company);
        $link->method('getPeople')->willReturn($people);
        $link->method('getLinkType')->willReturn($type);
        $link->method('getEnabled')->willReturn(true);

        return $link;
    }
}
