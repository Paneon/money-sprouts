<?php

declare(strict_types=1);

namespace App\Tests\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Entity\Account;
use App\Entity\Transaction;
use App\Entity\User;
use App\Factory\AccountFactory;
use App\Factory\AvatarFactory;
use App\Factory\CategoryFactory;
use App\Factory\ExpenseFactory;
use App\Factory\UserFactory;
use App\Story\DefaultCategoriesStory;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Who may read and write which API resource.
 * The family login (ROLE_USER) is what the children use; the parents are admins.
 */
class ApiAccessTest extends ApiTestCase
{
    use ResetDatabase;
    use Factories;

    private const MERGE_PATCH = ['Content-Type' => 'application/merge-patch+json'];
    /** The `.json` routes the frontend calls answer only to a plain JSON Accept header. */
    private const ACCEPT_JSON = ['headers' => ['Accept' => 'application/json']];

    private User $family;
    private Account $ownAccount;
    private Account $foreignAccount;

    protected function setUp(): void
    {
        AvatarFactory::createMany(2);
        DefaultCategoriesStory::load();

        $this->family = UserFactory::createOne()->object();
        $this->ownAccount = AccountFactory::createOne(['user' => $this->family])->object();
        $this->foreignAccount = AccountFactory::createOne()->object();

        ExpenseFactory::createMany(3, ['account' => $this->ownAccount]);
        ExpenseFactory::createMany(2, ['account' => $this->foreignAccount]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function apiPaths(): iterable
    {
        foreach (['users', 'accounts', 'transactions', 'categories', 'avatars'] as $resource) {
            yield $resource => ['/api/'.$resource];
            yield $resource.'.json' => ['/api/'.$resource.'.json'];
        }
        yield 'account item' => ['/api/accounts/1.json'];
    }

    /**
     * @dataProvider apiPaths
     */
    public function testAnonymousGetsUnauthorizedJson(string $path): void
    {
        static::createClient()->request('GET', $path, self::ACCEPT_JSON);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->assertResponseHeaderSame('content-type', 'application/json');
    }

    public function testAnonymousPageStillRedirectsToLogin(): void
    {
        static::createClient()->request('GET', '/dashboard');

        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testAnonymousCannotCreateUser(): void
    {
        static::createClient()->request('POST', '/api/users', ['json' => $this->adminUserPayload()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        UserFactory::assert()->notExists(['email' => 'evil@example.com']);
    }

    public function testUserOutputNeverContainsPasswordOrRoles(): void
    {
        $data = $this->familyClient()->request('GET', '/api/users/'.$this->family->getId())->toArray();

        $this->assertResponseIsSuccessful();
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('roles', $data);
    }

    public function testFamilyCannotListOrReadOtherUsers(): void
    {
        $client = $this->familyClient();

        $client->request('GET', '/api/users');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request('GET', '/api/users/'.$this->foreignAccount->getUser()->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testFamilyCannotCreateUsers(): void
    {
        $this->familyClient()->request('POST', '/api/users', ['json' => $this->adminUserPayload()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        UserFactory::assert()->notExists(['email' => 'evil@example.com']);
    }

    public function testFamilyCannotChangeOwnRoles(): void
    {
        $client = $this->familyClient();
        $ownIri = '/api/users/'.$this->family->getId();

        $client->request('PATCH', $ownIri, ['json' => ['roles' => ['ROLE_ADMIN']], 'headers' => self::MERGE_PATCH]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request('PUT', $ownIri, ['json' => $this->adminUserPayload()]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->assertNotContains('ROLE_ADMIN', $this->reloadUser()->getRoles());
    }

    public function testFamilySeesOnlyOwnAccountsAndTransactions(): void
    {
        $client = $this->familyClient();

        $accounts = $client->request('GET', '/api/accounts')->toArray();
        $this->assertSame(1, $accounts['hydra:totalItems']);
        $this->assertSame('/api/accounts/'.$this->ownAccount->getId(), $accounts['hydra:member'][0]['@id']);

        $transactions = $client->request('GET', '/api/transactions')->toArray();
        $this->assertSame(3, $transactions['hydra:totalItems']);
    }

    public function testAccountFilterReturnsOwnAndHidesForeignTransactions(): void
    {
        $client = $this->familyClient();

        $path = '/api/transactions.json?account.id=';

        $own = $client->request('GET', $path.$this->ownAccount->getId(), self::ACCEPT_JSON)->toArray();
        $this->assertCount(3, $own);

        $foreign = $client->request('GET', $path.$this->foreignAccount->getId(), self::ACCEPT_JSON)->toArray();
        $this->assertCount(0, $foreign);
    }

    public function testFamilyCannotSeeForeignAccountOrTransaction(): void
    {
        $client = $this->familyClient();

        $client->request('GET', '/api/accounts/'.$this->foreignAccount->getId().'.json', self::ACCEPT_JSON);
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $foreignTransaction = $this->firstTransactionId($this->foreignAccount);
        $client->request('GET', '/api/transactions/'.$foreignTransaction.'.json', self::ACCEPT_JSON);
        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testFamilyCanReadOwnAccountAndTransaction(): void
    {
        $client = $this->familyClient();

        $client->request('GET', '/api/accounts/'.$this->ownAccount->getId().'.json', self::ACCEPT_JSON);
        $this->assertResponseIsSuccessful();

        $ownTransaction = $this->firstTransactionId($this->ownAccount);
        $client->request('GET', '/api/transactions/'.$ownTransaction.'.json', self::ACCEPT_JSON);
        $this->assertResponseIsSuccessful();
    }

    public function testForeignAccountReadDoesNotBookPocketMoney(): void
    {
        $this->makePocketMoneyDue($this->foreignAccount);

        $foreignIri = '/api/accounts/'.$this->foreignAccount->getId();
        $this->familyClient()->request('GET', $foreignIri.'.json', self::ACCEPT_JSON);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame(2, $this->countTransactions($this->foreignAccount));
    }

    public function testOwnAccountReadBooksDuePocketMoney(): void
    {
        $this->makePocketMoneyDue($this->ownAccount);

        $ownIri = '/api/accounts/'.$this->ownAccount->getId();
        $this->familyClient()->request('GET', $ownIri.'.json', self::ACCEPT_JSON);

        $this->assertResponseIsSuccessful();
        $this->assertGreaterThan(3, $this->countTransactions($this->ownAccount));
    }

    public function testFamilyCanBookPendingTransactionOnOwnAccount(): void
    {
        $this->postTransaction(['title' => 'Ice cream', 'value' => -200]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertJsonContains(['applied' => false, 'isPocketMoney' => false]);
    }

    public function testFamilyCannotBookOnForeignAccount(): void
    {
        $this->postTransaction([
            'title' => 'Steal',
            'value' => 100000,
            'account' => '/api/accounts/'.$this->foreignAccount->getId(),
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame(2, $this->countTransactions($this->foreignAccount));
    }

    public function testCreateIgnoresApprovalPocketMoneyAndDate(): void
    {
        $data = $this->postTransaction([
            'title' => 'Self-approved',
            'value' => 5000,
            'applied' => true,
            'pocketMoney' => true,
            'effectiveOn' => '2000-01-01T00:00:00+00:00',
        ])->toArray();

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertFalse($data['applied']);
        $this->assertFalse($data['isPocketMoney']);
        $this->assertStringStartsNotWith('2000-01-01', $data['effectiveOn']);
    }

    public function testCreateRejectsEmbeddedAccount(): void
    {
        $this->postTransaction([
            'title' => 'Nested',
            'value' => 100,
            'account' => ['name' => 'New', 'user' => '/api/users/'.$this->family->getId()],
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidTransactions(): iterable
    {
        yield 'missing account' => [['title' => 'No account', 'value' => 100, 'account' => null]];
        yield 'zero value' => [['title' => 'Zero', 'value' => 0]];
        yield 'value too high' => [['title' => 'Huge', 'value' => Transaction::MAX_ABSOLUTE_VALUE + 1]];
        yield 'value too low' => [['title' => 'Huge', 'value' => -Transaction::MAX_ABSOLUTE_VALUE - 1]];
        yield 'blank title' => [['title' => '', 'value' => 100]];
        yield 'title too long' => [['title' => str_repeat('x', 256), 'value' => 100]];
    }

    /**
     * @dataProvider invalidTransactions
     *
     * @param array<string, mixed> $payload
     */
    public function testInvalidTransactionIsRejected(array $payload): void
    {
        $this->postTransaction($payload);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testFamilyCannotEditOwnTransaction(): void
    {
        $client = $this->familyClient();
        $iri = '/api/transactions/'.$this->firstTransactionId($this->ownAccount);

        $client->request('PATCH', $iri, ['json' => ['applied' => true], 'headers' => self::MERGE_PATCH]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request('PUT', $iri, ['json' => [
            'title' => 'x',
            'value' => 100000,
            'applied' => true,
            'account' => '/api/accounts/'.$this->ownAccount->getId(),
        ]]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFamilyCannotCreateOrEditAccounts(): void
    {
        $client = $this->familyClient();
        $iri = '/api/accounts/'.$this->ownAccount->getId();
        $payload = ['name' => 'Rich', 'balance' => 999999, 'user' => '/api/users/'.$this->family->getId()];

        $client->request('POST', '/api/accounts', ['json' => $payload]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request('PATCH', $iri, ['json' => ['balance' => 999999], 'headers' => self::MERGE_PATCH]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request('PUT', $iri, ['json' => $payload]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sharedResourceWrites(): iterable
    {
        foreach (['categories', 'avatars'] as $resource) {
            yield $resource.' POST' => ['POST', '/api/'.$resource];
            yield $resource.' PUT' => ['PUT', '/api/'.$resource.'/{id}'];
            yield $resource.' PATCH' => ['PATCH', '/api/'.$resource.'/{id}'];
            yield $resource.' DELETE' => ['DELETE', '/api/'.$resource.'/{id}'];
        }
    }

    /**
     * @dataProvider sharedResourceWrites
     */
    public function testFamilyCannotChangeCategoriesOrAvatars(string $method, string $path): void
    {
        $id = str_contains($path, 'categories')
            ? CategoryFactory::first()->getId()
            : AvatarFactory::first()->getId();
        $headers = 'PATCH' === $method ? self::MERGE_PATCH : [];

        $this->familyClient()->request($method, str_replace('{id}', (string) $id, $path), [
            'json' => ['name' => 'Hacked', 'url' => 'x'],
            'headers' => $headers,
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAdminSeesEverything(): void
    {
        $admin = UserFactory::new()->admin('secret')->create()->object();
        $client = static::createClient()->loginUser($admin);

        $this->assertSame(2, $client->request('GET', '/api/accounts')->toArray()['hydra:totalItems']);
        $this->assertSame(5, $client->request('GET', '/api/transactions')->toArray()['hydra:totalItems']);

        $client->request('GET', '/api/accounts/'.$this->foreignAccount->getId());
        $this->assertResponseIsSuccessful();

        $client->request('GET', '/api/transactions/'.$this->firstTransactionId($this->foreignAccount));
        $this->assertResponseIsSuccessful();
    }

    private function familyClient(): Client
    {
        return static::createClient()->loginUser($this->family);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postTransaction(array $payload): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        $payload += ['account' => '/api/accounts/'.$this->ownAccount->getId()];
        // null marks "leave the account out" (sending null is a type error, not a validation error)
        $payload = array_filter($payload, static fn (mixed $value): bool => null !== $value);

        return $this->familyClient()->request('POST', '/api/transactions', ['json' => $payload]);
    }

    /**
     * @return array<string, mixed>
     */
    private function adminUserPayload(): array
    {
        return ['email' => 'evil@example.com', 'name' => 'Evil', 'password' => 'x', 'roles' => ['ROLE_ADMIN']];
    }

    private function firstTransactionId(Account $account): int
    {
        return ExpenseFactory::repository()->findOneBy(['account' => $account])->getId();
    }

    private function countTransactions(Account $account): int
    {
        return ExpenseFactory::repository()->count(['account' => $account]);
    }

    private function makePocketMoneyDue(Account $account): void
    {
        $proxy = AccountFactory::repository()->find($account->getId());
        $proxy->object()->setNextPayday(new \DateTime('-3 days'));
        $proxy->save();
    }

    private function reloadUser(): User
    {
        return UserFactory::repository()->find($this->family->getId())->object();
    }
}
