<?php

namespace App\Entity;

use App\Repository\ParticipantRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ParticipantRepository::class)]
class Participant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Session::class, inversedBy: 'participants')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Session $session;

    #[ORM\Column(length: 100)]
    private string $name = '';

    #[ORM\Column(length: 64, unique: true)]
    private string $token;

    #[ORM\Column]
    private \DateTimeImmutable $joinedAt;

    /** Date à laquelle une personne s'est désignée comme étant ce participant (null = nom encore libre). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $claimedAt = null;

    /** @var Collection<int, Vote> */
    #[ORM\OneToMany(targetEntity: Vote::class, mappedBy: 'participant', cascade: ['remove'])]
    private Collection $votes;

    public function __construct()
    {
        $this->joinedAt = new \DateTimeImmutable();
        $this->token = bin2hex(random_bytes(16));
        $this->votes = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getSession(): Session
    {
        return $this->session;
    }

    public function setSession(Session $session): static
    {
        $this->session = $session;

        return $this;
    }

    public function getJoinedAt(): \DateTimeImmutable
    {
        return $this->joinedAt;
    }

    public function getClaimedAt(): ?\DateTimeImmutable
    {
        return $this->claimedAt;
    }

    public function isClaimed(): bool
    {
        return $this->claimedAt instanceof \DateTimeImmutable;
    }

    public function claim(): static
    {
        $this->claimedAt = new \DateTimeImmutable();

        return $this;
    }

    /**
     * Libère le nom ET révoque l'ancien lien personnel : l'ancien token (et les appareils qui l'avaient confirmé)
     * ne donnent plus aucun droit.
     */
    public function release(): static
    {
        $this->claimedAt = null;
        $this->token = bin2hex(random_bytes(16));

        return $this;
    }

    /** @return Collection<int, Vote> */
    public function getVotes(): Collection
    {
        return $this->votes;
    }

    public function hasVotedOn(Question $question): bool
    {
        foreach ($this->votes as $vote) {
            if ($vote->getQuestion() === $question) {
                return true;
            }
        }

        return false;
    }
}
