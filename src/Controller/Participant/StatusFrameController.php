<?php

namespace App\Controller\Participant;

use App\Entity\Participant;
use App\Entity\Question;
use App\Repository\ParticipantRepository;
use App\Service\ClosedQuestionResults;
use App\Service\ParticipantAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class StatusFrameController extends AbstractController
{
    public function __construct(private readonly ParticipantRepository $participantRepository, private readonly ParticipantAccess $participantAccess, private readonly ClosedQuestionResults $closedQuestionResults)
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

        return $this->render('participant/_status_frame.html.twig', [
            'participant' => $participant,
            'session' => $session,
            'activeQuestion' => $activeQuestion,
            'alreadyVoted' => $alreadyVoted,
            'closedResults' => $this->closedQuestionResults->forSession($session),
        ]);
    }
}
