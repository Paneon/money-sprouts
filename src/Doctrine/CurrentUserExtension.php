<?php

declare(strict_types=1);

namespace App\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryBuilderHelper;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Account;
use App\Entity\Transaction;
use App\Entity\User;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Restricts API reads of users, accounts and transactions to the logged-in family login.
 * Admins (the parents) see everything. Items outside the scope are not found (404),
 * so their ids are not revealed.
 */
final class CurrentUserExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(private readonly Security $security)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $this->restrictToCurrentUser($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    /**
     * @param array<string, mixed> $identifiers
     * @param array<string, mixed> $context
     */
    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $this->restrictToCurrentUser($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    private function restrictToCurrentUser(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
    ): void {
        if (!in_array($resourceClass, [User::class, Account::class, Transaction::class], true)) {
            return;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $parameter = $queryNameGenerator->generateParameterName('current_user');
        $ownerPath = $this->ownerPath($queryBuilder, $queryNameGenerator, $resourceClass);
        $queryBuilder
            ->andWhere(sprintf('%s = :%s', $ownerPath, $parameter))
            ->setParameter($parameter, $user);
    }

    private function ownerPath(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
    ): string {
        $rootAlias = $queryBuilder->getRootAliases()[0];

        return match ($resourceClass) {
            User::class => $rootAlias,
            Account::class => $rootAlias.'.user',
            Transaction::class => QueryBuilderHelper::addJoinOnce(
                $queryBuilder,
                $queryNameGenerator,
                $rootAlias,
                'account'
            ).'.user',
            default => throw new \LogicException(sprintf('%s is not scoped to a user.', $resourceClass)),
        };
    }
}
