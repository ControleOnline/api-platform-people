<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Entity\Document;
use ControleOnline\Entity\Email;
use ControleOnline\Entity\People;
use ControleOnline\Entity\Phone;
use ControleOnline\Service\PeopleRoleService;
use ControleOnline\Service\PeopleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * phone, email and document are keys (unique in the database): an existing row is reused, never inserted again
 * (api-platform-integration#130).
 */
class PeopleServiceKeysTest extends TestCase
{
    public function testAnOwnerlessPhoneIsReusedInsteadOfInsertedAgain(): void
    {
        $existing = new Phone();
        $people = $this->people(10);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');

        $phone = $this->service($em, phone: $existing)->addPhone($people, ['ddi' => 55, 'ddd' => 11, 'phone' => 900000000]);

        self::assertSame($existing, $phone);
        self::assertSame($people, $phone->getPeople());
    }

    public function testAPhoneOfAnotherPeopleIsNotTakenAndNamesItsOwner(): void
    {
        $existing = new Phone();
        $existing->setPeople($this->people(20));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');

        $this->expectExceptionMessage('Phone is in use by people 20');
        $this->service($em, phone: $existing)->addPhone($this->people(10), ['ddi' => 55, 'ddd' => 11, 'phone' => 900000000]);
    }

    public function testANewPhoneIsInserted(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::isInstanceOf(Phone::class));

        $phone = $this->service($em)->addPhone($this->people(10), ['ddi' => 0, 'ddd' => 11, 'phone' => 900000000]);

        self::assertSame(55, $phone->getDdi());
    }

    public function testAnOwnerlessEmailIsReused(): void
    {
        $existing = new Email();
        $people = $this->people(10);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');

        self::assertSame($existing, $this->service($em, email: $existing)->addEmail($people, 'a@example.com'));
        self::assertSame($people, $existing->getPeople());
    }

    public function testAnOwnerlessDocumentIsReused(): void
    {
        $existing = new Document();
        $people = $this->people(10);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');

        self::assertSame($existing, $this->service($em, document: $existing)->addDocument($people, '12345678901', 'CPF'));
        self::assertSame($people, $existing->getPeople());
    }

    public function testADocumentOfAnotherPeopleIsNotTaken(): void
    {
        $existing = new Document();
        $existing->setPeople($this->people(20));

        $this->expectExceptionMessage('Document is in use by people 20');
        $this->service($this->createStub(EntityManagerInterface::class), document: $existing)->addDocument($this->people(10), '12345678901', 'CPF');
    }

    private function people(int $id): People
    {
        $people = $this->createStub(People::class);
        $people->method('getId')->willReturn($id);

        return $people;
    }

    private function service(EntityManagerInterface $em, ?Phone $phone = null, ?Email $email = null, ?Document $document = null): PeopleService
    {
        return new class ($em, $phone, $email, $document, $this->createStub(TokenStorageInterface::class), $this->createStub(PeopleRoleService::class)) extends PeopleService {
            public function __construct(EntityManagerInterface $em, private ?Phone $phone, private ?Email $email, private ?Document $document, TokenStorageInterface $tokens, PeopleRoleService $roles)
            {
                parent::__construct($em, $tokens, $roles, new RequestStack());
            }

            public function getPhone(int $ddi, int $ddd, string $phone): ?Phone
            {
                return $this->phone;
            }

            public function getEmail(string $email): ?Email
            {
                return $this->email;
            }

            public function getDocument(string $document_number, ?string $document_type = null): ?Document
            {
                return $this->document;
            }
        };
    }
}
