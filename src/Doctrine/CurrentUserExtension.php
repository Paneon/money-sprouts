<?php

declare(strict_types=1);

namespace App\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Account;
use App\Entity\Transaction;
use App\Entity\User;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Restricts API collections of accounts and transactions to the logged-in family.
 * Admins see everything.
 */
final class CurrentUserExtension implements QueryCollectionExtensionInterface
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
        if (!in_array($resourceClass, [Account::class, Transaction::class], true)) {
            return;
        }

        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $user = $this->security->getUser();
        $rootAlias = $queryBuilder->getRootAliases()[0];
        $userParameter = $queryNameGenerator->generateParameterName('current_user');

        if (!$user instanceof User) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        if (Transaction::class === $resourceClass) {
            $accountAlias = $queryNameGenerator->generateJoinAlias('account');
            $queryBuilder->join(sprintf('%s.account', $rootAlias), $accountAlias);
            $rootAlias = $accountAlias;
        }

        $queryBuilder
            ->andWhere(sprintf('%s.user = :%s', $rootAlias, $userParameter))
            ->setParameter($userParameter, $user);
    }
}
