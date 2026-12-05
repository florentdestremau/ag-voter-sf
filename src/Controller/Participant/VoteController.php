<?php

namespace App\Controller\Participant;

use App\Entity\Participant;
use App\Entity\Question;
use App\Repository\ParticipantRepository;
use App\Repository\VoteRepository;
use App\Service\ParticipantAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class VoteController extends AbstractController
{
    public function __construct(private readonly ParticipantRepository $participantRepository, private readonly VoteRepository $voteRepository, private readonly ParticipantAccess $participantAccess)
    {
    }

    #[Route('/p/{token}', name: 'participant_vote')]
    public function __invoke(string $token, Request $request): Response
    {
        $participant = $this->participantRepository->findByToken($token);
        if (!$participant instanceof Participant) {
            throw $this->createNotFoundException('Participant introuvable.');
        }

        $session = $participant->getSession();

        // L'appareil n'a pas confirmé ce lien personnel : on demande confirmation (POST) au lieu d'agir sur un simple GET.
        if (!$this->participantAccess->isAuthorized($request, $participant)) {
            return $this->render('participant/confirm.html.twig', [
                'participant' => $participant,
                'session' => $session,
            ]);
        }

        $activeQuestion = $session->getActiveQuestion();
        $alreadyVoted = $activeQuestion instanceof Question && $participant->hasVotedOn($activeQuestion);

        // Build results for closed questions
        $closedResults = [];
        foreach ($session->getQuestions() as $question) {
            if ($question->isClosed()) {
                $rawResults = $this->voteRepository->getResultsForQuestion($question);
                $totalVotes = array_sum(array_column($rawResults, 'count'));
                $byChoice = [];
                foreach ($rawResults as $rawResult) {
                    $byChoice[(int) $rawResult['choice_id']] = (int) $rawResult['count'];
                }

                $closedResults[(int) $question->getId()] = [
                    'question' => $question,
                    'byChoice' => $byChoice,
                    'total' => $totalVotes,
                    'freeTexts' => $this->voteRepository->getFreeTextsForQuestion($question),
                ];
            }
        }

        return $this->render('participant/vote.html.twig', [
            'participant' => $participant,
            'session' => $session,
            'activeQuestion' => $activeQuestion,
            'alreadyVoted' => $alreadyVoted,
            'closedResults' => $closedResults,
        ]);
    }
}
