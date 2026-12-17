<?php

declare(strict_types=1);

namespace App\Tests\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use App\Entity\Account;
use App\Entity\User;
use App\Factory\AccountFactory;
use App\Factory\AvatarFactory;
use App\Factory\ExpenseFactory;
use App\Factory\UserFactory;
use App\Story\DefaultCategoriesStory;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Who may read and write which API resource.
 */
class ApiAccessTest extends ApiTestCase
{
    use ResetDatabase;
    use Factories;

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
        }
    }

    /**
     * @dataProvider apiPaths
     */
    public function testAnonymousCannotReadApi(string $path): void
    {
        static::createClient()->request('GET', $path);

        $this->assertResponseRedirects('http://localhost/login');
    }

    public function testAnonymousCannotCreateUser(): void
    {
        static::createClient()->request('POST', '/api/users', ['json' => [
            'email' => 'evil@example.com',
            'name' => 'Evil',
            'password' => 'x',
            'roles' => ['ROLE_ADMIN'],
        ]]);

        $this->assertResponseRedirects('http://localhost/login');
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
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFamilyCannotChangeOwnRoles(): void
    {
        $this->familyClient()->request('PATCH', '/api/users/'.$this->family->getId(), [
            'json' => ['roles' => ['ROLE_ADMIN']],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFamilySeesOnlyOwnAccountsAndTransactions(): void
    {
        $client = $this->familyClient();

        $accounts = $client->request('GET', '/api/accounts')->toArray();
        $this->assertSame(1, $accounts['hydra:totalItems']);
        $this->assertSame('/api/accounts/'.$this->ownAccount->getId(), $accounts['hydra:member'][0]['@id']);

        $transactions = $client->request('GET', '/api/transactions')->toArray();
        $this->assertSame(3, $transactions['hydra:totalItems']);

        $filtered = $client->request(
            'GET',
            '/api/transactions?account.id='.$this->foreignAccount->getId()
        )->toArray();
        $this->assertSame(0, $filtered['hydra:totalItems']);
    }

    public function testFamilyCannotReadForeignAccountOrTransaction(): void
    {
        $client = $this->familyClient();

        $client->request('GET', '/api/accounts/'.$this->foreignAccount->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $foreignTransaction = $this->foreignAccount->getTransactions()->first();
        $client->request('GET', '/api/transactions/'.$foreignTransaction->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFamilyCanReadOwnAccount(): void
    {
        $this->familyClient()->request('GET', '/api/accounts/'.$this->ownAccount->getId());

        $this->assertResponseIsSuccessful();
    }

    public function testFamilyCanBookPendingTransactionOnOwnAccount(): void
    {
        $this->familyClient()->request('POST', '/api/transactions', ['json' => [
            'title' => 'Ice cream',
            'value' => -200,
            'account' => '/api/accounts/'.$this->ownAccount->getId(),
        ]]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertJsonContains(['applied' => false]);
    }

    public function testFamilyCannotBookOnForeignAccount(): void
    {
        $this->familyClient()->request('POST', '/api/transactions', ['json' => [
            'title' => 'Steal',
            'value' => 100000,
            'account' => '/api/accounts/'.$this->foreignAccount->getId(),
        ]]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFamilyCannotBypassParentApproval(): void
    {
        $this->familyClient()->request('POST', '/api/transactions', ['json' => [
            'title' => 'Self-approved',
            'value' => 100000,
            'applied' => true,
            'account' => '/api/accounts/'.$this->ownAccount->getId(),
        ]]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFamilyCannotEditTransactionsOrAccounts(): void
    {
        $client = $this->familyClient();
        $ownTransaction = $this->ownAccount->getTransactions()->first();
        $patch = ['headers' => ['Content-Type' => 'application/merge-patch+json']];

        $client->request('PATCH', '/api/transactions/'.$ownTransaction->getId(), $patch + [
            'json' => ['applied' => true],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->request('PATCH', '/api/accounts/'.$this->ownAccount->getId(), $patch + [
            'json' => ['balance' => 999999],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFamilyCannotChangeCategories(): void
    {
        $this->familyClient()->request('POST', '/api/categories', ['json' => ['name' => 'Hacked']]);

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
    }

    private function familyClient(): Client
    {
        return static::createClient()->loginUser($this->family);
    }
}
