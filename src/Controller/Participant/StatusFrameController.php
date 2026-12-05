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

class StatusFrameController extends AbstractController
{
    public function __construct(private readonly ParticipantRepository $participantRepository, private readonly VoteRepository $voteRepository, private readonly ParticipantAccess $participantAccess)
    {
    }

    #[Route('/p/{token}/status', name: 'participant_status_frame')]
    public function __invoke(string $token, Request $request): Response
    {
        $participant = $this->participantRepository->findByToken($token);
        // Lien libéré (token révoqué) ou participant retiré : on retrouve la session grâce à l'appareil, s'il la connaît.
        if (!$participant instanceof Participant) {
            return $this->render('participant/_removed_frame.html.twig', [
                'sessionToken' => $this->participantAccess->findSessionTokenFor($request, $token),
            ], new Response('', Response::HTTP_OK));
        }

        if (!$this->participantAccess->isAuthorized($request, $participant)) {
            return $this->render('participant/_removed_frame.html.twig', [
                'sessionToken' => null,
                'confirmToken' => $participant->getToken(),
            ], new Response('', Response::HTTP_OK));
        }

        $session = $participant->getSession();
        $activeQuestion = $session->getActiveQuestion();
        $alreadyVoted = $activeQuestion instanceof Question && $participant->hasVotedOn($activeQuestion);

        // Build results for closed questions
        $closedResults = [];
        foreach ($session->getQuestions() as $question) {
            if ($question->isClosed()) {
                $rawResults = $this->voteRepository->getResultsForQuestion($question);
                $totalVotes = array_sum(array_column($rawResults, 'count'));
                $byChoice = [];
                foreach ($rawResults as $row) {
                    $byChoice[(int) $row['choice_id']] = (int) $row['count'];
                }

                $freeTexts = [];
                foreach ($this->voteRepository->getFreeTextsForQuestion($question) as $row) {
                    $freeTexts[(int) $row['choice_id']][] = $row['free_text'];
                }

                $closedResults[(int) $question->getId()] = [
                    'question' => $question,
                    'byChoice' => $byChoice,
                    'freeTexts' => $freeTexts,
                    'total' => $totalVotes,
                ];
            }
        }

        return $this->render('participant/_status_frame.html.twig', [
            'participant' => $participant,
            'session' => $session,
            'activeQuestion' => $activeQuestion,
            'alreadyVoted' => $alreadyVoted,
            'closedResults' => $closedResults,
        ]);
    }
}
