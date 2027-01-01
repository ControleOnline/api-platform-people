<?php

namespace ControleOnline\Service;

use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface as Security;

class PeopleRoleService
{
    /**
     * Request attributes set by the OAuth token of an external client, e.g. the MCP (controleonline/users,
     * OAuthAccessTokenAuthenticator): the delegated claims and the companies ticked on consent.
     */
    public const OAUTH_DELEGATED_CLAIMS_ATTRIBUTE = 'oauth_delegated_claims';
    public const OAUTH_COMPANY_IDS_ATTRIBUTE = 'oauth_company_ids';

    /** Main company of the current domain; every cache below belongs to one domain + database. */
    private ?People $mainCompany = null;
    private ?string $cacheScope = null;

    private array $directLinksCache = [];
    private array $commercialChainCache = [];
    private array $grantedRolesCache = [];
    private array $accessibleCompaniesCache = [];
    private array $companyPermissionsCache = [];

    public function __construct(
        private EntityManagerInterface $manager,
        private Security $security,
        private DomainService $domainService,
        private ?RequestStack $requestStack = null,
    ) {}

    public function getMainCompany(): People
    {
        $this->syncCacheScope();
        if ($this->mainCompany instanceof People) {
            return $this->mainCompany;
        }

        return $this->mainCompany = $this->domainService->getPeopleDomain()->getPeople();
    }

    /**
     * A worker serves every tenant (and, for queued chats, several company domains) in one process:
     * the main company and the access caches are dropped whenever the domain or the database changes.
     * It used to be a static main company, so the first domain resolved in a worker decided the access
     * of every later job (app-community#1768).
     */
    private function syncCacheScope(): void
    {
        try {
            $domain = (string) $this->domainService->getDomain();
        } catch (\Throwable) {
            $domain = '';
        }
        try {
            $database = (string) $this->manager->getConnection()->getDatabase();
        } catch (\Throwable) {
            $database = '';
        }
        $scope = $domain . '@' . $database;
        if ($scope === $this->cacheScope) {
            return;
        }

        $this->cacheScope = $scope;
        $this->mainCompany = null;
        $this->directLinksCache = [];
        $this->commercialChainCache = [];
        $this->grantedRolesCache = [];
        $this->accessibleCompaniesCache = [];
        $this->companyPermissionsCache = [];
    }

    public function getCurrentPeople(): ?People
    {
        $user = $this->security->getToken()?->getUser();

        if (!is_object($user) || !method_exists($user, 'getPeople')) {
            return null;
        }

        $people = $user->getPeople();

        return $people instanceof People ? $people : null;
    }

    public function getGrantedRoles(?People $people = null): array
    {
        $people ??= $this->getCurrentPeople();
        if (!$people instanceof People) {
            return [];
        }

        $cacheKey = $this->buildCacheKey($people);
        if (isset($this->grantedRolesCache[$cacheKey])) {
            return $this->grantedRolesCache[$cacheKey];
        }

        $roles = [];

        foreach ($this->getActiveDirectLinks($people) as $link) {
            $company = $link->getCompany();
            if (!$company instanceof People || !$this->companyHasPanelAccess($company)) {
                continue;
            }

            $role = PeopleLink::toRole((string) $link->getLinkType());
            if ($role !== null) {
                $roles[] = $role;
            }

            if (
                $this->isMainCompany($company)
                && in_array($link->getLinkType(), PeopleLink::ADMIN_LINK, true)
            ) {
                $roles[] = 'ROLE_SUPER';
            }
        }

        return $this->grantedRolesCache[$cacheKey] = array_values(array_unique($roles));
    }

    public function getAccessibleLinksForPeople(?People $people = null, ?array $linkTypes = null): array
    {
        $people ??= $this->getCurrentPeople();
        if (!$people instanceof People) {
            return [];
        }

        $allowedTypes = $this->normalizeLinkTypes($linkTypes ?? PeopleLink::HUMAN_LINK);
        $links = [];

        foreach ($this->getActiveDirectLinks($people) as $link) {
            $company = $link->getCompany();
            if (
                !$company instanceof People
                || !in_array($link->getLinkType(), $allowedTypes, true)
                || !$this->companyHasPanelAccess($company)
            ) {
                continue;
            }

            $links[] = $link;
        }

        return $links;
    }

    public function getDirectLinksForPeople(?People $people = null, ?array $linkTypes = null): array
    {
        $people ??= $this->getCurrentPeople();
        if (!$people instanceof People) {
            return [];
        }

        $allowedTypes = $this->normalizeLinkTypes($linkTypes ?? PeopleLink::HUMAN_LINK);
        $links = [];

        foreach ($this->getActiveDirectLinks($people) as $link) {
            if (!in_array($link->getLinkType(), $allowedTypes, true)) {
                continue;
            }

            $links[] = $link;
        }

        return $links;
    }

    public function getAccessibleCompaniesForPeople(?People $people = null, ?array $linkTypes = null): array
    {
        $people ??= $this->getCurrentPeople();
        if (!$people instanceof People) {
            return [];
        }

        $consented = $this->consentedCompanyIds($people);
        $cacheKey = $this->buildCacheKey($people) . ':' . implode(',', $this->normalizeLinkTypes($linkTypes ?? PeopleLink::HUMAN_LINK))
            . ($consented === null ? '' : ':consented=' . implode(',', $consented));
        if (isset($this->accessibleCompaniesCache[$cacheKey])) {
            return $this->accessibleCompaniesCache[$cacheKey];
        }

        $companies = [];
        foreach ($this->getAccessibleLinksForPeople($people, $linkTypes) as $link) {
            $company = $link->getCompany();
            if (!$company instanceof People || ($consented !== null && !in_array((int) $company->getId(), $consented, true))) {
                continue;
            }

            $companies[$company->getId()] = $company;
        }

        return $this->accessibleCompaniesCache[$cacheKey] = array_values($companies);
    }

    public function canAccessCompany(People $company, ?People $people = null, ?array $linkTypes = null): bool
    {
        $people ??= $this->getCurrentPeople();
        if (!$people instanceof People) {
            return false;
        }

        $accessibleCompanies = $this->getAccessibleCompaniesForPeople($people, $linkTypes);
        $accessibleIds = array_map(
            static fn(People $accessibleCompany): int => (int) $accessibleCompany->getId(),
            $accessibleCompanies
        );

        $companyId = (int) $company->getId();
        if ($companyId !== 0 && in_array($companyId, $accessibleIds, true)) {
            return true;
        }

        // Commercial chain: user linked to a parent (e.g. franqueadora) may manage
        // people_links of client/provider/franchisee companies under that parent.
        // Without this, POST people_link employee on client-details returns 403.
        if ($accessibleIds === []) {
            return false;
        }

        // An external client (the MCP) operates only the companies the user is directly linked to, never the
        // commercial chain (api-platform-mcp#284, api-community#1156).
        if ($this->isDelegatedRequestFor($people)) {
            return false;
        }

        return $this->isCompanyInAccessibleCommercialChain($company, $accessibleIds);
    }

    /**
     * Companies ticked on the OAuth consent of the current request, when $people is the one signed in with it.
     * Every company scope of the API reads getAccessibleCompaniesForPeople(), so an MCP token consented for one
     * company no longer reads or writes the others the user is linked to (api-community#1156).
     *
     * @return list<int>|null null when there is no such restriction
     */
    private function consentedCompanyIds(People $people): ?array
    {
        $request = $this->requestStack?->getMainRequest();
        $consented = $request?->attributes->get(self::OAUTH_COMPANY_IDS_ATTRIBUTE);
        if (!is_array($consented) || !$this->isCurrentPeople($people)) {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', $consented)));
        sort($ids);

        return $ids;
    }

    private function isDelegatedRequestFor(People $people): bool
    {
        $request = $this->requestStack?->getMainRequest();

        return $request !== null
            && $request->attributes->has(self::OAUTH_DELEGATED_CLAIMS_ATTRIBUTE)
            && $this->isCurrentPeople($people);
    }

    private function isCurrentPeople(People $people): bool
    {
        $current = $this->getCurrentPeople();

        return $current instanceof People && (int) $current->getId() === (int) $people->getId();
    }

    /**
     * True when $company is reachable as PANEL_LINK (client/provider/franchisee/filial)
     * under any company the user already can access.
     */
    private function isCompanyInAccessibleCommercialChain(People $company, array $accessibleIds, array $visited = []): bool
    {
        $companyId = (int) $company->getId();
        if ($companyId === 0 || isset($visited[$companyId])) {
            return false;
        }
        $visited[$companyId] = true;

        foreach ($this->manager->getRepository(PeopleLink::class)->findBy(['people' => $company]) as $link) {
            if (!$link instanceof PeopleLink || !$link->getEnabled()) {
                continue;
            }
            if (!in_array($link->getLinkType(), PeopleLink::PANEL_LINK, true)) {
                continue;
            }

            $parent = $link->getCompany();
            if (!$parent instanceof People || !$parent->getEnabled()) {
                continue;
            }

            $parentId = (int) $parent->getId();
            if ($parentId !== 0 && in_array($parentId, $accessibleIds, true)) {
                return true;
            }

            if ($this->isCompanyInAccessibleCommercialChain($parent, $accessibleIds, $visited)) {
                return true;
            }
        }

        return false;
    }

    public function getCompanyPermissions(People $company, ?People $people = null): array
    {
        $people ??= $this->getCurrentPeople();
        if (!$people instanceof People) {
            return ['guest'];
        }

        $cacheKey = $this->buildCacheKey($people) . ':' . (int) $company->getId();
        if (isset($this->companyPermissionsCache[$cacheKey])) {
            return $this->companyPermissionsCache[$cacheKey];
        }

        $permissions = [];

        foreach ($this->getActiveDirectLinks($people) as $link) {
            $linkedCompany = $link->getCompany();
            if (
                !$linkedCompany instanceof People
                || (int) $linkedCompany->getId() !== (int) $company->getId()
                || !$this->companyHasPanelAccess($linkedCompany)
            ) {
                continue;
            }

            $permissions[] = (string) $link->getLinkType();
        }

        if ($this->isSuperAdmin($people)) {
            $permissions[] = 'super';
        }

        $permissions = array_merge(
            $permissions,
            $this->resolveCommercialChainRoles($company) ?? []
        );

        $permissions = array_values(array_unique(array_filter($permissions)));

        if ($permissions === []) {
            $permissions = ['guest'];
        }

        return $this->companyPermissionsCache[$cacheKey] = $permissions;
    }

    public function isSuperAdmin(?People $people = null): bool
    {
        return in_array('ROLE_SUPER', $this->getGrantedRoles($people), true);
    }

    /**
     * Every company of the main company's commercial chain (clients, franchisees, providers, branches,
     * recursively), companies only (people type J), main company first. Used for the super admin's scope
     * in the MCP read tools (app-community#1778), never for the panel's company selector.
     *
     * @return list<People>
     */
    public function getPanelCompanies(int $limit = 5000): array
    {
        $main = $this->getMainCompany();
        $companies = [(int) $main->getId() => $main];
        $frontier = [$main];
        while ($frontier !== [] && count($companies) < $limit) {
            $links = $this->manager->getRepository(PeopleLink::class)->findBy([
                'company' => $frontier,
                'linkType' => PeopleLink::PANEL_LINK,
            ]);
            $frontier = [];
            foreach ($links as $link) {
                $company = $link->getPeople();
                if (
                    !$company instanceof People
                    || !$link->getEnabled()
                    || !$company->getEnabled()
                    || strtoupper((string) $company->getPeopleType()) !== 'J'
                    || isset($companies[(int) $company->getId()])
                ) {
                    continue;
                }
                $companies[(int) $company->getId()] = $company;
                $frontier[] = $company;
                if (count($companies) >= $limit) {
                    break;
                }
            }
        }

        return array_values($companies);
    }

    public function canAdministerCompany(People $company, ?People $people = null): bool
    {
        return array_intersect(
            [...PeopleLink::ADMIN_LINK, 'super'],
            $this->getCompanyPermissions($company, $people)
        ) !== [];
    }

    public function getAllRoles(People $people): array
    {
        $currentPeople = $this->getCurrentPeople();

        if ($currentPeople instanceof People && (int) $currentPeople->getId() === (int) $people->getId()) {
            return $this->normalizeRoleLabels($this->getGrantedRoles($currentPeople));
        }

        return $this->getCompanyPermissions($people, $currentPeople);
    }

    public function isFranchisee(People $people): bool
    {
        return in_array('ROLE_FRANCHISEE', $this->getGrantedRoles($people), true);
    }

    public function isSalesman(People $people): bool
    {
        return in_array('ROLE_SALESMAN', $this->getGrantedRoles($people), true);
    }

    public function companyHasPanelAccess(People $company): bool
    {
        return $this->resolveCommercialChainRoles($company) !== null;
    }

    private function getActiveDirectLinks(People $people): array
    {
        $cacheKey = $this->buildCacheKey($people);
        if (isset($this->directLinksCache[$cacheKey])) {
            return $this->directLinksCache[$cacheKey];
        }

        $links = [];
        foreach ($this->manager->getRepository(PeopleLink::class)->findBy(['people' => $people]) as $link) {
            $company = $link->getCompany();
            if (
                !$company instanceof People
                || !$link->getEnabled()
                || !$company->getEnabled()
            ) {
                continue;
            }

            $links[] = $link;
        }

        return $this->directLinksCache[$cacheKey] = $links;
    }

    private function resolveCommercialChainRoles(People $company, array $visited = []): ?array
    {
        if ($visited === []) {
            $this->syncCacheScope();
        }
        $cacheKey = (int) $company->getId();
        if ($visited === [] && array_key_exists($cacheKey, $this->commercialChainCache)) {
            return $this->commercialChainCache[$cacheKey];
        }

        if ($this->isMainCompany($company)) {
            return [];
        }

        if (isset($visited[$cacheKey])) {
            return null;
        }

        $visited[$cacheKey] = true;

        foreach ($this->manager->getRepository(PeopleLink::class)->findBy(['people' => $company]) as $link) {
            $parentCompany = $link->getCompany();
            if (
                !$parentCompany instanceof People
                || !$link->getEnabled()
                || !$parentCompany->getEnabled()
                || !in_array($link->getLinkType(), PeopleLink::PANEL_LINK, true)
            ) {
                continue;
            }

            $parentChainRoles = $this->resolveCommercialChainRoles($parentCompany, $visited);
            if ($parentChainRoles === null) {
                continue;
            }

            $resolvedRoles = array_values(array_unique(array_merge(
                [(string) $link->getLinkType()],
                $parentChainRoles
            )));

            if ($visited === [$cacheKey => true]) {
                $this->commercialChainCache[$cacheKey] = $resolvedRoles;
            }

            return $resolvedRoles;
        }

        if ($visited === [$cacheKey => true]) {
            $this->commercialChainCache[$cacheKey] = null;
        }

        return null;
    }

    private function normalizeRoleLabels(array $roles): array
    {
        return array_values(array_unique(array_map(function (string $role): string {
            return strtolower(preg_replace('/^ROLE_/', '', $role));
        }, $roles)));
    }

    private function isMainCompany(People $company): bool
    {
        return (int) $company->getId() === (int) $this->getMainCompany()->getId();
    }

    private function normalizeLinkTypes(array $linkTypes): array
    {
        return array_values(array_unique(array_map(static function (string $linkType): string {
            return trim(strtolower($linkType));
        }, $linkTypes)));
    }

    private function buildCacheKey(People $people): string
    {
        $this->syncCacheScope();

        return (string) $people->getId();
    }
}
