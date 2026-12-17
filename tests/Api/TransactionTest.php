<?php

declare(strict_types=1);

namespace App\Tests\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Entity\Transaction;
use App\Enum\TransactionType;
use App\Factory\AccountFactory;
use App\Factory\AvatarFactory;
use App\Factory\ExpenseFactory;
use App\Factory\UserFactory;
use App\Story\DefaultCategoriesStory;
use App\Story\DefaultTransactionStory;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class TransactionTest extends ApiTestCase
{
    use ResetDatabase, Factories;

    private $user;

    public function setUp(): void
    {
        AvatarFactory::createMany(2);
        $this->user = UserFactory::createOne();
        AccountFactory::createMany(2);
    }

    public function testGetCollection(): void
    {
        DefaultCategoriesStory::load();
        DefaultTransactionStory::load();

        $admin = UserFactory::new()->admin('secret')->create()->object();
        $response = static::createClient()->loginUser($admin)->request('GET', '/api/transactions');
        $this->assertResponseIsSuccessful();
        // Asserts that the returned content type is JSON-LD (the default)
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
        // Asserts that the returned JSON is a superset of this one
        $this->assertJsonContains([
            '@context' => '/api/contexts/Transaction',
            '@id' => '/api/transactions',
            '@type' => 'hydra:Collection',
            'hydra:totalItems' => 10,
        ]);
        
        // Because test fixtures are automatically loaded between each test, you can assert on them
        $this->assertCount(10, $response->toArray()['hydra:member']);
        // Asserts that the returned JSON is validated by the JSON Schema generated for this resource by API Platform
        // This generated JSON Schema is also used in the OpenAPI spec!
        $this->assertMatchesResourceCollectionJsonSchema(Transaction::class);
    }

    public function testCreateTransaction(): void
    {
        $account = AccountFactory::random();
        $randomAccount = $account->getId();
        $client = static::createClient()->loginUser($account->getUser());
        $response = $client->request('POST', '/api/transactions', ['json' => [
            'title' => 'Some Transaction',
            'account' => '/api/accounts/' . $randomAccount,
            'type' => TransactionType::EARNING,
            'value' => 1000,
        ]]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
        $this->assertJsonContains([
            '@context' => '/api/contexts/Transaction',
            '@type' => 'Transaction',
            'title' => 'Some Transaction',
            'account' => '/api/accounts/' . $randomAccount,
        ]);
        $this->assertMatchesRegularExpression('~^/api/transactions/\d+$~', $response->toArray()['@id']);
        $this->assertMatchesResourceItemJsonSchema(Transaction::class);
    }

    public function testCreateInvalidTransaction(): void
    {
        $userIri = '/api/users/' . $this->user->getId();
        $admin = UserFactory::new()->admin('secret')->create()->object();
        static::createClient()->loginUser($admin)->request('POST', '/api/transactions', ['json' => [
            'user' => $userIri,
            'title' => 'Some Transaction',
        ]]);
        $this->assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json; charset=utf-8');
        $this->assertJsonContains([
            '@context' => '/api/contexts/Error',
            '@type' => 'hydra:Error',
            'hydra:title' => 'An error occurred',
        ]);
    }

    public function testUpdateTransaction(): void
    {
        DefaultCategoriesStory::load();
        $transaction = ExpenseFactory::createOne();

        $admin = UserFactory::new()->admin('secret')->create()->object();
        $client = static::createClient()->loginUser($admin);

        // Use the PATCH method here to do a partial update
        $client->request('PATCH', '/api/transactions/' . $transaction->getId(), [
            'json' => [
                'title' => 'New Title',
            ],
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
            ]
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertJsonContains([
            '@id' => '/api/transactions/' . $transaction->getId(),
            'title' => 'New Title',
        ]);
    }

    public function testDeleteTransactionNotAllowed(): void
    {
        DefaultCategoriesStory::load();
        $transaction = ExpenseFactory::createOne();
        $admin = UserFactory::new()->admin('secret')->create()->object();
        $client = static::createClient()->loginUser($admin);
        $client->request('DELETE', '/api/transactions/' . $transaction->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
    }
}
