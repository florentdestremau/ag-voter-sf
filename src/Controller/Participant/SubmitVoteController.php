<?php

namespace App\Controller\Participant;

use App\Entity\Participant;
use App\Entity\Question;
use App\Entity\Vote;
use App\Repository\ChoiceRepository;
use App\Repository\ParticipantRepository;
use App\Service\ParticipantAccess;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SubmitVoteController extends AbstractController
{
    public function __construct(private readonly ParticipantRepository $participantRepository, private readonly ChoiceRepository $choiceRepository, private readonly EntityManagerInterface $entityManager, private readonly ParticipantAccess $participantAccess)
    {
    }

    #[Route('/p/{token}/submit-vote', name: 'participant_submit_vote', methods: ['POST'])]
    public function __invoke(string $token, Request $request): Response
    {
        $participant = $this->participantRepository->findByToken($token);
        if (!$participant instanceof Participant) {
            throw $this->createNotFoundException('Participant introuvable.');
        }

        // Le token du lien ne suffit pas : l'appareil doit l'avoir confirmé (voir ParticipantAccess).
        if (!$this->participantAccess->isAuthorized($request, $participant)) {
            return $this->redirectToRoute('participant_vote', ['token' => $token]);
        }

        $session = $participant->getSession();
        $activeQuestion = $session->getActiveQuestion();

        if (!$activeQuestion instanceof Question) {
            $this->addFlash('error', 'Aucune question active.');

            return $this->redirectToRoute('participant_vote', ['token' => $token]);
        }

        if ($participant->hasVotedOn($activeQuestion)) {
            $this->addFlash('info', 'Vous avez déjà voté sur cette question.');

            return $this->redirectToRoute('participant_vote', ['token' => $token]);
        }

        $choiceId = (int) $request->request->get('choice_id');
        $choice = $this->choiceRepository->find($choiceId);

        if (!$choice || $choice->getQuestion() !== $activeQuestion) {
            $this->addFlash('error', 'Choix invalide.');

            return $this->redirectToRoute('participant_vote', ['token' => $token]);
        }

        $freeText = null;
        if ($choice->isAllowFreeText()) {
            $freeText = mb_substr(trim($request->request->getString('free_text')), 0, 500);
            if ('' === $freeText) {
                $freeText = null;
            }
        }

        $vote = new Vote();
        $vote->setParticipant($participant);
        $vote->setQuestion($activeQuestion);
        $vote->setChoice($choice);
        $vote->setFreeText($freeText);

        $this->entityManager->persist($vote);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Deux envois simultanés : le vote est déjà enregistré, l'unicité (participant, question) a joué son rôle.
            $this->addFlash('info', 'Vous avez déjà voté sur cette question.');

            return $this->redirectToRoute('participant_vote', ['token' => $token]);
        }

        $this->addFlash('success', 'Vote enregistré !');

        return $this->redirectToRoute('participant_vote', ['token' => $token]);
    }
}
