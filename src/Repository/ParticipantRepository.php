<?php

namespace App\Repository;

use App\Entity\Participant;
use App\Entity\Session;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Participant>
 */
class ParticipantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Participant::class);
    }

    public function findByToken(string $token): ?Participant
    {
        return $this->findOneBy(['token' => $token]);
    }

    /**
     * Prend un nom de façon atomique : ne réussit que si personne ne l'a déjà pris.
     * Protège contre deux personnes qui cliquent sur le même nom au même moment.
     */
    public function claim(Participant $participant): bool
    {
        $updated = $this->createQueryBuilder('p')
            ->update()
            ->set('p.claimedAt', ':now')
            ->where('p.id = :id')
            ->andWhere('p.claimedAt IS NULL')
            ->setParameter('now', new \DateTimeImmutable(), 'datetime_immutable')
            ->setParameter('id', $participant->getId())
            ->getQuery()
            ->execute();

        if ($updated > 0) {
            $this->getEntityManager()->refresh($participant);
        }

        return $updated > 0;
    }

    /**
     * @return list<Participant>
     */
    public function findBySessionOrderedByName(Session $session): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.session = :session')
            ->setParameter('session', $session)
            ->orderBy('p.name', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
