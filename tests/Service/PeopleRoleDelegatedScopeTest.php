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
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * A token of an external client (the MCP) only reaches the companies ticked on consent and never the commercial
 * chain (api-community#1156). The owner of company 1 is also linked to 3 and 4; consented for 1 only, the MCP
 * listed the orders of 3 and 4, because every company scope of the API read all of the user's links.
 */
class PeopleRoleDelegatedScopeTest extends TestCase
{
    private const MCP_TOKEN = ['oauth_delegated_claims' => ['aud' => 'mcp'], 'oauth_company_ids' => [1]];

    private People $owner;
    private People $mainCompany;
    private People $controle;
    private People $gyros;
    private People $recantos;
    private People $franchisee;
    /** @var array<int, list<PeopleLink>> */
    private array $links;

    protected function setUp(): void
    {
        $this->owner = $this->people(7);
        $this->mainCompany = $this->people(99);
        $this->controle = $this->people(1);
        $this->gyros = $this->people(3);
        $this->recantos = $this->people(4);
        $this->franchisee = $this->people(50);
        $this->links = [
            7 => [
                $this->link($this->controle, $this->owner, 'owner'),
                $this->link($this->gyros, $this->owner, 'owner'),
                $this->link($this->recantos, $this->owner, 'employee'),
            ],
            1 => [$this->link($this->mainCompany, $this->controle, 'client')],
            3 => [$this->link($this->mainCompany, $this->gyros, 'client')],
            4 => [$this->link($this->mainCompany, $this->recantos, 'client')],
            50 => [$this->link($this->controle, $this->franchisee, 'franchisee')],
            99 => [],
        ];
    }

    public function testConsentedTokenOnlyReachesTheTickedCompanies(): void
    {
        $service = $this->service(self::MCP_TOKEN);

        // getMyCompanies() of every module (orders, invoices, products...) reads this list.
        self::assertSame([1], $this->ids($service->getAccessibleCompaniesForPeople()));
        self::assertSame([1], $this->ids($service->getAccessibleCompaniesForPeople($this->owner, PeopleLink::EMPLOYEE_LINK)));
        // Writes check canAccessCompany().
        self::assertTrue($service->canAccessCompany($this->controle));
        self::assertFalse($service->canAccessCompany($this->gyros), 'company 3 was not ticked on consent');
        self::assertFalse($service->canAccessCompany($this->recantos), 'company 4 was not ticked on consent');
    }

    public function testDelegatedTokenNeverReachesTheCommercialChain(): void
    {
        $service = $this->service(['oauth_delegated_claims' => ['aud' => 'mcp']]);

        self::assertSame([1, 3, 4], $this->ids($service->getAccessibleCompaniesForPeople()));
        self::assertFalse($service->canAccessCompany($this->franchisee), 'a franchisee of company 1 is chain, not a direct link');
    }

    public function testSessionLoginKeepsEveryLinkAndTheChain(): void
    {
        $service = $this->service([]);

        self::assertSame([1, 3, 4], $this->ids($service->getAccessibleCompaniesForPeople()));
        self::assertTrue($service->canAccessCompany($this->franchisee));
    }

    public function testConsentDoesNotNarrowSomeoneElse(): void
    {
        $colleague = $this->people(8);
        $this->links[8] = [$this->link($this->gyros, $colleague, 'employee')];
        $service = $this->service(self::MCP_TOKEN);

        self::assertSame([3], $this->ids($service->getAccessibleCompaniesForPeople($colleague)));
    }

    public function testConsentIsNotServedFromTheSessionCache(): void
    {
        $stack = new RequestStack();
        $service = $this->service([], $stack);
        self::assertSame([1, 3, 4], $this->ids($service->getAccessibleCompaniesForPeople()));

        $stack->push(new Request([], [], ['oauth_delegated_claims' => [], 'oauth_company_ids' => [3]]));
        self::assertSame([3], $this->ids($service->getAccessibleCompaniesForPeople()));
    }

    private function service(array $attributes, ?RequestStack $stack = null): PeopleRoleService
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(
            fn (array $criteria): array => ($criteria['people'] ?? null) instanceof People
                ? ($this->links[(int) $criteria['people']->getId()] ?? [])
                : []
        );
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getRepository')->with(PeopleLink::class)->willReturn($repository);

        $user = $this->user($this->owner);
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $security = $this->createMock(TokenStorageInterface::class);
        $security->method('getToken')->willReturn($token);

        $peopleDomain = $this->createMock(PeopleDomain::class);
        $peopleDomain->method('getPeople')->willReturn($this->mainCompany);
        $domainService = $this->createMock(DomainService::class);
        $domainService->method('getPeopleDomain')->willReturn($peopleDomain);

        if ($stack === null) {
            $stack = new RequestStack();
            $stack->push(new Request([], [], $attributes));
        }

        return new PeopleRoleService($manager, $security, $domainService, $stack);
    }

    /**
     * Inside the API the real TokenInterface::getUser() returns ?UserInterface; the module's own CI uses the
     * untyped stub of tests/bootstrap.php.
     */
    private function user(People $people): object
    {
        if (interface_exists(\Symfony\Component\Security\Core\User\UserInterface::class)) {
            return new class ($people) implements \Symfony\Component\Security\Core\User\UserInterface {
                public function __construct(private People $people)
                {
                }

                public function getPeople(): People
                {
                    return $this->people;
                }

                public function getRoles(): array
                {
                    return [];
                }

                public function eraseCredentials(): void
                {
                }

                public function getUserIdentifier(): string
                {
                    return 'people-' . $this->people->getId();
                }
            };
        }

        return new class ($people) {
            public function __construct(private People $people)
            {
            }

            public function getPeople(): People
            {
                return $this->people;
            }
        };
    }

    private function people(int $id): People
    {
        $people = $this->createMock(People::class);
        $people->method('getId')->willReturn($id);
        $people->method('getEnabled')->willReturn(true);

        return $people;
    }

    private function link(People $company, People $people, string $type): PeopleLink
    {
        $link = new PeopleLink();
        $link->setCompany($company);
        $link->setPeople($people);
        $link->setLinkType($type);
        $link->setEnabled(true);

        return $link;
    }

    /** @return list<int> */
    private function ids(array $companies): array
    {
        $ids = array_map(static fn (People $company): int => (int) $company->getId(), $companies);
        sort($ids);

        return $ids;
    }
}
