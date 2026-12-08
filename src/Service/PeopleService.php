<?php
// Technical wiki: https://github.com/ControleOnline/api-platform-people/wiki/Cadastro-de-Pessoas-Contatos-Usuarios-e-Vendedores
// fluxo: cliente-cadastro, funcionario-cadastro, fornecedor-cadastro, minhas-empresas-cadastro, franquia-cadastro | etapa: people-service | wiki: https://github.com/ControleOnline/api-community/wiki/Venda-Producao

namespace ControleOnline\Service;

use ControleOnline\Entity\Document;
use ControleOnline\Entity\DocumentType;
use ControleOnline\Entity\Email;
use ControleOnline\Entity\ExtraData;
use ControleOnline\Entity\ExtraFields;
use ControleOnline\Entity\Language;
use ControleOnline\Entity\People;
use ControleOnline\Entity\PeopleLink;
use ControleOnline\Entity\Phone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface
as Security;
use Doctrine\ORM\QueryBuilder;
use Exception;

class PeopleService
{
  public const CHECKOUT_CPF_LOOKUP_CONTEXT = 'checkout-cpf-lookup';

  private $request;

  public function __construct(
    private EntityManagerInterface $manager,
    private Security               $security,
    private PeopleRoleService      $peopleRoleService,
    private RequestStack $requestStack,
  ) {
    $this->request  = $requestStack->getCurrentRequest();
  }

  public function prePersist(People $people)
  {
    $language = $this->manager->getRepository(Language::class)->findOneBy(['language' => 'pt-br']);
    $people->setLanguage($language);

    // Collaborator / contact create (POST /people with company + linkType):
    // default enable=0 hides the person from people_links listing which filters
    // active people only (PeopleActiveConstraint). Force enable for this flow
    // so Contatos shows the new contact after save (app-community#687).
    $request = $this->requestStack->getCurrentRequest();
    if ($request) {
      $payload = json_decode($request->getContent() ?: '{}');
      if (is_object($payload) && !empty($payload->linkType) && !empty($payload->company)) {
        $people->setEnabled(true);
      }
    }

    return $people;
  }

  public function addClient() {}


  public function discoveryLink(People $company, People $people, $linkType): PeopleLink
  {
    $peopleLink =   $this->manager->getRepository(PeopleLink::class)->findOneBy([
      'company' => $company,
      'people' => $people,
      'linkType' => $linkType
    ]);

    if (!$peopleLink)
      $peopleLink = $this->addLink($company, $people, $linkType);

    return $peopleLink;
  }


  public const IMPORT_CSV_HEADERS = [
    'Empresa',
    'CNPJ',
    'Segmento',
    'Responsavel',
    'Telefones',
    'Emails',
    'Endereco',
    'Bairro',
    'Cidade',
    'Estado',
    'CEP',
    'Numero',
    'Complemento',
  ];

  /**
   * Imports one CSV row (keyed by IMPORT_CSV_HEADERS; positional rows are accepted
   * too) and links the resulting people to $provider with $linkType.
   * Company (Empresa/CNPJ) is the main people; Responsavel becomes its employee.
   * Without Empresa, Responsavel itself is the imported people.
   */
  public function importFromCSV(array $rowData, People $provider, string $linkType = 'client'): People
  {
    $row = $this->normalizeImportRow($rowData);

    $companyName = $row['Empresa'];
    $contactName = $row['Responsavel'];
    $document = preg_replace('/\D/', '', $row['CNPJ']);
    $emails = $this->splitImportEmails($row['Emails']);
    $phones = $this->splitImportPhones($row['Telefones']);

    if ($companyName === '' && $contactName === '' && $document === '') {
      throw new Exception('Informe Empresa, CNPJ ou Responsavel.');
    }

    $mainName = $companyName !== '' ? $companyName : $contactName;
    $peopleType = $document !== ''
      ? $this->getPeopleTypeByDocumentLen($document)
      : ($companyName !== '' ? 'J' : 'F');

    $realPeople = $this->discoveryPeople(
      $document !== '' ? $document : null,
      $emails[0] ?? null,
      $phones[0] ?? [],
      $mainName,
      $peopleType
    );

    foreach (array_slice($emails, 1) as $email) {
      $this->tryImportStep(fn() => $this->addEmail($realPeople, $email));
    }

    foreach (array_slice($phones, 1) as $phone) {
      $this->tryImportStep(fn() => $this->addPhone($realPeople, $phone));
    }

    if ($companyName !== '' && $contactName !== '') {
      $contactPeople = $this->findLinkedPeopleByName($realPeople, $contactName, 'employee')
        ?? $this->discoveryPeople(null, null, [], $contactName, 'F');
      $this->discoveryLink($realPeople, $contactPeople, 'employee');
    }

    $this->discoveryLink($provider, $realPeople, $linkType);

    return $realPeople;
  }

  /** @return array<string, string> */
  public function normalizeImportRow(array $rowData): array
  {
    if (array_is_list($rowData)) {
      $rowData = array_combine(
        self::IMPORT_CSV_HEADERS,
        array_pad(array_slice($rowData, 0, count(self::IMPORT_CSV_HEADERS)), count(self::IMPORT_CSV_HEADERS), null)
      );
    }

    $row = [];
    foreach (self::IMPORT_CSV_HEADERS as $header) {
      $row[$header] = trim((string) ($rowData[$header] ?? ''));
    }

    return $row;
  }

  /** @return list<string> */
  public function splitImportEmails(string $value): array
  {
    $emails = [];
    foreach (preg_split('/[\s,;]+/', mb_strtolower($value)) ?: [] as $email) {
      if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $emails[$email] = $email;
      }
    }

    return array_values($emails);
  }

  /** @return list<array{ddi:int, ddd:int, phone:string}> */
  public function splitImportPhones(string $value): array
  {
    $phones = [];
    foreach (preg_split('/[,;\/|]+/', $value) ?: [] as $raw) {
      $digits = preg_replace('/\D/', '', $raw);
      if (strlen($digits) >= 12 && str_starts_with($digits, '55')) {
        $digits = substr($digits, 2);
      }
      if (strlen($digits) < 10 || strlen($digits) > 11) {
        continue;
      }
      $phones[$digits] = [
        'ddi' => 55,
        'ddd' => (int) substr($digits, 0, 2),
        'phone' => substr($digits, 2),
      ];
    }

    return array_values($phones);
  }

  private function findLinkedPeopleByName(People $company, string $name, string $linkType): ?People
  {
    $link = $this->manager->getRepository(PeopleLink::class)
      ->createQueryBuilder('pl')
      ->join('pl.people', 'p')
      ->andWhere('pl.company = :company')
      ->andWhere('pl.linkType = :linkType')
      ->andWhere('p.name = :name')
      ->setParameter('company', $company)
      ->setParameter('linkType', $linkType)
      ->setParameter('name', $name)
      ->setMaxResults(1)
      ->getQuery()
      ->getOneOrNullResult();

    return $link?->getPeople();
  }

  // Secondary e-mails/phones already owned by someone else must not reject the whole row.
  private function tryImportStep(callable $step): void
  {
    try {
      $step();
    } catch (\Throwable) {
    }
  }

  public function discoveryPeople(?string $document = null, ?string  $email = null, ?array $phone = [], ?string $name = null, ?string $peopleType = null): People
  {
    $people = null;

    // Tenta encontrar por documento
    if (!empty($document))
      $people = $this->getDocument($document)?->getPeople();

    // Se não encontrar por documento, tenta encontrar por email
    if (!$people && !empty($email))
      $people = $this->getEmail($email)?->getPeople();

    // Se não encontrar por documento ou email, tenta encontrar por telefone
    if (!$people && !empty($phone)) {

      // se tem os campos ddi, ddd e phone, tenta encontrar por telefone
      if (!empty($phone['ddi']) && !empty($phone['ddd']) && !empty($phone['phone'])) {
        // converte para inteiro para mandar par getPhone, que tem os campos como int
        $phone['ddi'] = (int)$phone['ddi'];
        $phone['ddd'] = (int)$phone['ddd'];
        $phone['phone'] = (int)$phone['phone'];
        $people = $this->getPhone($phone['ddi'], $phone['ddd'], $phone['phone'])?->getPeople();
      }
    }

    if (!$people) {
      $people = new People();
      $people->setName($name ?? 'Name not given');
      $people->setLanguage($this->manager->getRepository(Language::class)->findOneBy(['language' => 'pt-br']));
      $people->setPeopleType($peopleType ?: $this->getPeopleTypeByDocumentLen($document));
      $this->manager->persist($people);
      $this->manager->flush();
    }

    if ($document)
      $this->addDocument($people, $document);
    if ($email)
      $this->addEmail($people, $email);
    if ($phone)
      $this->addPhone($people, $phone);


    return $people;
  }

  public function addPhone(People $people, array $phone_number): Phone
  {

    if (!$phone_number['ddi']) $phone_number['ddi'] = 55;

    $phone_number['ddi'] = (int)$phone_number['ddi'];
    $phone_number['ddd'] = (int)$phone_number['ddd'];
    $phone_number['phone'] = (int)$phone_number['phone'];

    // phone, email and document are keys (unique in the database): reuse the existing row, never insert it twice.
    $phone = $this->getPhone($phone_number['ddi'], $phone_number['ddd'], $phone_number['phone']);
    if ($phone && $phone->getPeople()) {
      if ($phone->getPeople()->getId() != $people->getId())
        throw new Exception("Phone is in use by people " . $phone->getPeople()->getId(), 1);
    } elseif ($phone) {
      $phone->setPeople($people);
      $this->manager->flush();
    } else {
      $phone = new Phone();
      $phone->setDdi((int) $phone_number['ddi']);
      $phone->setDdd((int) $phone_number['ddd']);
      $phone->setPhone((int) $phone_number['phone']);
      $phone->setPeople($people);
      $this->manager->persist($phone);
      $this->manager->flush();
    }

    return  $phone;
  }
  public function addDocument(People $people, string|int $document_number, ?string $document_type = null): Document
  {
    $document = $this->getDocument($document_number, $document_type);
    if ($document && $document->getPeople()) {
      if ($document->getPeople()->getId() != $people->getId())
        throw new Exception("Document is in use by people " . $document->getPeople()->getId(), 1);
    } elseif ($document) {
      $document->setPeople($people);
      $this->manager->flush();
    } else {
      $document_type = $document_type ? $this->discoveryDocumentType($document_type) : $this->discoveryDocumentType($this->getDocumentTypeByDocumentLen($document_number));
      $document = new Document();
      $document->setDocument((int)$document_number);
      $document->setDocumentType($document_type);
      $document->setPeople($people);
      $this->manager->persist($document);
      $this->manager->flush();
    }

    return  $document;
  }

  public function addEmail(People $people, string $email_str): Email
  {
    $email = $this->getEmail($email_str);
    if ($email && $email->getPeople()) {
      if ($email->getPeople()->getId() != $people->getId())
        throw new Exception("Email is in use by people " . $email->getPeople()->getId(), 1);
    } elseif ($email) {
      $email->setPeople($people);
      $this->manager->flush();
    } else {
      $email = new Email();
      $email->setEmail(trim($email_str));
      $email->setPeople($people);
      $this->manager->persist($email);
      $this->manager->flush();
    }

    return  $email;
  }

  public function getEmail(string $email): ?Email
  {
    $normalizedEmail = trim($email);
    if ($normalizedEmail === '') {
      return null;
    }

    return $this->manager->createQueryBuilder()
      ->select('email')
      ->from(Email::class, 'email')
      ->andWhere('email.email = :email')
      ->setParameter('email', $normalizedEmail)
      ->setMaxResults(1)
      ->getQuery()
      ->getOneOrNullResult();
  }

  public function getPhone(int $ddi, int $ddd, string $phone): ?Phone
  {
    return $this->manager->createQueryBuilder()
      ->select('phone')
      ->from(Phone::class, 'phone')
      ->andWhere('phone.ddi = :ddi')
      ->andWhere('phone.ddd = :ddd')
      ->andWhere('phone.phone = :phone')
      ->setParameter('ddi', $ddi)
      ->setParameter('ddd', $ddd)
      ->setParameter('phone', $phone)
      ->setMaxResults(1)
      ->getQuery()
      ->getOneOrNullResult();
  }


  public function discoveryDocumentType(string $document_type): DocumentType
  {
    $documentType = $this->manager->createQueryBuilder()
      ->select('documentType')
      ->from(DocumentType::class, 'documentType')
      ->andWhere('documentType.documentType = :documentType')
      ->setParameter('documentType', $document_type)
      ->setMaxResults(1)
      ->getQuery()
      ->getOneOrNullResult();

    if (!$documentType) {
      $documentType = new DocumentType();
      $documentType->setDocumentType($document_type);
      $documentType->setPeopleType($this->getPeopleTypeByDocumentType($document_type));
      $this->manager->persist($documentType);
      $this->manager->flush();
    }

    return $documentType;
  }

  private function getPeopleTypeByDocumentType(string $documentType): string
  {
    return strtoupper(trim($documentType)) === 'CNPJ' ? 'J' : 'F';
  }

  public function getDocument(string $document_number, ?string $document_type = null): ?Document
  {
    if (!$document_type) {
      $document_type = $this->getDocumentTypeByDocumentLen($document_number);
    }

    return $this->manager->createQueryBuilder()
      ->select('document')
      ->from(Document::class, 'document')
      ->innerJoin('document.documentType', 'documentType')
      ->andWhere('document.document = :documentNumber')
      ->andWhere('documentType.documentType = :documentType')
      ->setParameter('documentNumber', $document_number)
      ->setParameter('documentType', $document_type)
      ->setMaxResults(1)
      ->getQuery()
      ->getOneOrNullResult();
  }

  public function getPeopleTypeByDocumentLen(?string $document_number = null)
  {
    return strlen($document_number) > 11 ? 'J' : 'F';
  }

  public function getDocumentTypeByDocumentLen(?string $document_number = null)
  {
    return strlen($document_number) > 11 ? 'CNPJ' : 'CPF';
  }

  public function postPersist(People $people)
  {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) return;
    $payload   = json_decode($request->getContent());
    if (isset($payload->linkType)) {
      $company = $this->manager->getRepository(People::class)->find(preg_replace('/\D/', '', $payload->company));
      if ($company)
        $this->discoveryLink($company, $people, $payload->linkType);
      else {
        $link = $this->manager->getRepository(People::class)->find(preg_replace('/\D/', '', $payload->link));
        if ($payload->linkType == 'employee' && $link) {
          $this->discoveryLink($people, $link, $payload->linkType);
          if ($payload->people_document)
            $this->addDocument($people, $payload->people_document);
        }
      }
    }
  }

  public function addLink(People $company, People $people, $linkType): PeopleLink
  {

    $peopleLink = $this->manager->getRepository(PeopleLink::class)->findOneBy([
      'company' => $company,
      'people' => $people,
      'linkType' => $linkType
    ]);

    if (!$peopleLink)
      $peopleLink = new PeopleLink();

    $peopleLink->setCompany($company);
    $peopleLink->setPeople($people);
    $peopleLink->setLinkType($linkType);

    $this->manager->persist($peopleLink);
    $this->manager->flush();
    return  $peopleLink;
  }

  public function securityFilter(QueryBuilder $queryBuilder, $resourceClass = null, $applyTo = null, $rootAlias = null): void
  {
    $this->checkLink($queryBuilder, $resourceClass, $applyTo, $rootAlias);
  }

  public function checkLink(QueryBuilder $queryBuilder, $resourceClass = null, $applyTo = null, $rootAlias = null): void
  {
    $request = $this->requestStack->getCurrentRequest();
    $link     = $request?->query->get('link', null);
    $company  = $request?->query->get('company', null);
    $linkType = $this->resolveQueryArrayOrScalar($request, 'linkType');

    $myPeople = $this->getMyPeople();
    $myCompanies = $this->getMyCompanies();
    $myCompanyIds = array_map(
      static fn(People $company): int => (int) $company->getId(),
      $myCompanies
    );
    $requestedCompanyId = $company
      ? (int) preg_replace('/\D/', '', (string) $company)
      : null;

    if (
      $requestedCompanyId
      && $this->isLoyaltyCpfSearchContext($request?->query->get('context', null), $linkType)
    ) {
      $mainCompanyId = $this->resolveMainCompanyId();
      if (
        $mainCompanyId !== null
        && $requestedCompanyId === $mainCompanyId
        && $myCompanyIds !== []
        && !in_array($mainCompanyId, $myCompanyIds, true)
      ) {
        $myCompanyIds[] = $mainCompanyId;
      }
    }

    if (!$myPeople && $myCompanyIds === []) {
      $queryBuilder->andWhere('1 = 0');
      return;
    }

    // Checkout CPF lookup: exact CPF match across the base (no link visibility),
    // allowed only for a company the user belongs to.
    if (trim((string) $request?->query->get('context', '')) === self::CHECKOUT_CPF_LOOKUP_CONTEXT) {
      // `cpf` is preferred: the generic `search` param is also applied by CustomOrFilter as
      // LIKE '%value%' on the bigint document column, which never matches a CPF starting with 0.
      $cpf = preg_replace('/\D/', '', (string) ($request?->query->get('cpf') ?: $request?->query->get('search', '')));
      $cpf = $cpf !== '' ? str_pad($cpf, 11, '0', STR_PAD_LEFT) : $cpf;
      if (
        strlen($cpf) !== 11
        || !$requestedCompanyId
        || !in_array($requestedCompanyId, $myCompanyIds, true)
      ) {
        $queryBuilder->andWhere('1 = 0');
        return;
      }

      $lookupPeopleId = $this->getDocument($cpf, 'CPF')?->getPeople()?->getId();
      if (!$lookupPeopleId) {
        $queryBuilder->andWhere('1 = 0');
        return;
      }

      $queryBuilder->andWhere(sprintf('%s.id = :lookupPeopleId', $rootAlias));
      $queryBuilder->setParameter('lookupPeopleId', (int) $lookupPeopleId);
      return;
    }

    if (!$link && !$company && !$linkType) {
      $visiblePeopleIds = $this->resolveVisiblePeopleIds($myPeople, $myCompanyIds);
      if ($visiblePeopleIds === []) {
        $queryBuilder->andWhere('1 = 0');
        return;
      }

      $queryBuilder->andWhere(sprintf('%s.id IN(:peopleVisibilityIds)', $rootAlias));
      $queryBuilder->setParameter('peopleVisibilityIds', $visiblePeopleIds);
      return;
    }

    $aliases = $queryBuilder->getAllAliases();
    if (!in_array('PeopleLink', $aliases, true)) {
      $queryBuilder->leftJoin(
        PeopleLink::class,
        'PeopleLink',
        'WITH',
        sprintf('(PeopleLink.company = %s.id OR PeopleLink.people = %s.id)', $rootAlias, $rootAlias)
      );
    }

    if ($linkType) {
      $linkTypes = is_array($linkType) ? $linkType : [$linkType];
      $queryBuilder->andWhere('PeopleLink.linkType IN(:linkType)');
      $queryBuilder->setParameter('linkType', $linkTypes);
    }

    if ($company) {
      if (!in_array($requestedCompanyId, $myCompanyIds, true)) {
        $queryBuilder->andWhere('1 = 0');
        return;
      }

      $queryBuilder->andWhere('PeopleLink.company = :requestedCompany');
      $queryBuilder->setParameter('requestedCompany', $requestedCompanyId);
    }

    if ($link) {
      $requestedLinkId = (int) preg_replace('/\D/', '', $link);
      $queryBuilder->andWhere(
        $queryBuilder->expr()->orX(
          'PeopleLink.people = :requestedLink',
          sprintf('%s.id = :requestedLink', $rootAlias)
        )
      );
      $queryBuilder->setParameter('requestedLink', $requestedLinkId);
    }

    $visibilityConditions = [];
    if ($myPeople) {
      $visibilityConditions[] = sprintf('%s.id = :myPeopleId', $rootAlias);
      $visibilityConditions[] = 'PeopleLink.people = :myPeopleId';
      $queryBuilder->setParameter('myPeopleId', (int) $myPeople->getId());
    }

    if ($myCompanyIds !== []) {
      $visibilityConditions[] = 'PeopleLink.company IN(:myCompanies)';
      $visibilityConditions[] = 'PeopleLink.people IN(:myCompanies)';
      $visibilityConditions[] = sprintf('%s.id IN(:myCompanies)', $rootAlias);
      $queryBuilder->setParameter('myCompanies', $myCompanyIds);
    }

    if ($visibilityConditions !== []) {
      $queryBuilder->andWhere($queryBuilder->expr()->orX(...$visibilityConditions));
    }
  }

  private function resolveVisiblePeopleIds(?People $myPeople, array $myCompanyIds): array
  {
    $visiblePeopleIds = [];

    if ($myPeople) {
      $visiblePeopleIds[] = (int) $myPeople->getId();
    }

    foreach ($myCompanyIds as $companyId) {
      $visiblePeopleIds[] = (int) $companyId;
    }

    $visibilityConditions = [];
    $visibilityQueryBuilder = $this->manager->createQueryBuilder()
      ->select(
        'DISTINCT IDENTITY(visibleLink.company) AS companyId',
        'IDENTITY(visibleLink.people) AS peopleId'
      )
      ->from(PeopleLink::class, 'visibleLink');

    if ($myPeople) {
      $visibilityConditions[] = 'visibleLink.people = :visibleMyPeopleId';
      $visibilityQueryBuilder->setParameter('visibleMyPeopleId', (int) $myPeople->getId());
    }

    if ($myCompanyIds !== []) {
      $visibilityConditions[] = 'visibleLink.company IN(:visibleMyCompanies)';
      $visibilityConditions[] = 'visibleLink.people IN(:visibleMyCompanies)';
      $visibilityQueryBuilder->setParameter('visibleMyCompanies', $myCompanyIds);
    }

    if ($visibilityConditions !== []) {
      $visibilityQueryBuilder->andWhere($visibilityQueryBuilder->expr()->orX(...$visibilityConditions));

      foreach ($visibilityQueryBuilder->getQuery()->getArrayResult() as $visibleLink) {
        foreach (['companyId', 'peopleId'] as $field) {
          if (isset($visibleLink[$field])) {
            $visiblePeopleIds[] = (int) $visibleLink[$field];
          }
        }
      }
    }

    return array_values(array_unique(array_filter(
      $visiblePeopleIds,
      static fn(int $peopleId): bool => $peopleId > 0
    )));
  }

  private function isLoyaltyCpfSearchContext(mixed $context, mixed $linkType): bool
  {
    if (trim((string) $context) !== 'loyalty-cpf') {
      return false;
    }

    $linkTypes = is_array($linkType) ? $linkType : [$linkType];
    $normalizedLinkTypes = array_values(array_unique(array_filter(array_map(
      static fn(mixed $value): string => trim(strtolower((string) $value)),
      $linkTypes
    ))));

    return in_array('client', $normalizedLinkTypes, true);
  }

  private function resolveMainCompanyId(): ?int
  {
    try {
      return (int) $this->peopleRoleService->getMainCompany()->getId();
    } catch (\Throwable) {
      return null;
    }
  }

  private function resolveQueryArrayOrScalar(mixed $request, string $key): mixed
  {
    if (!$request) {
      return null;
    }

    $value = $request->query->get($key, null);
    if ($value !== null) {
      return $value;
    }

    return $request->query->all()[$key] ?? null;
  }


  public function checkCompany($type, QueryBuilder $queryBuilder, $resourceClass = null, $applyTo = null, $rootAlias = null): void
  {
    $request = $this->requestStack->getCurrentRequest();
    $companies = array_map(
      static fn(People $company): int => (int) $company->getId(),
      $this->getMyCompanies()
    );

    if ($companies === []) {
      $queryBuilder->andWhere('1 = 0');
      return;
    }

    $queryBuilder->andWhere(sprintf('%s.' . $type . ' IN(:companies)', $rootAlias, $rootAlias));
    $queryBuilder->setParameter('companies', $companies);

    if ($payer = $request?->query->get('company', null)) {
      $queryBuilder->andWhere(sprintf('%s.' . $type . ' IN(:people)', $rootAlias));
      $queryBuilder->setParameter('people', preg_replace("/[^0-9]/", "", $payer));
    }
  }

  public function getMyPeople(): ?People
  {
    $token = $this->security->getToken();
    if (!$token) return null;
    /**
     * @var \ControleOnline\Entity\User $currentUser
     */
    $currentUser  =  $token->getUser();
    if (!is_object($currentUser) || !method_exists($currentUser, 'getPeople')) return null;
    return $currentUser->getPeople();
  }

  public function getMyCompanies(?array $companyType = PeopleLink::EMPLOYEE_LINK): array
  {
    return $this->peopleRoleService->getAccessibleCompaniesForPeople(
      $this->getMyPeople(),
      $companyType
    );
  }

  public function canAccessCompany(People $company, ?People $people = null, ?array $linkTypes = null): bool
  {
    return $this->peopleRoleService->canAccessCompany(
      $company,
      $people ?? $this->getMyPeople(),
      $linkTypes
    );
  }
}
