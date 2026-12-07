<?php

namespace App\Controller\Admin;

use App\Entity\Question;
use App\Repository\SessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/** Désactive une question en attente (elle reste dans la liste mais ne peut plus être activée), ou la réactive. */
class QuestionToggleController extends AbstractController
{
    #[Route('/admin/sessions/{sessionId}/questions/{id}/toggle', name: 'admin_question_toggle', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function __invoke(int $sessionId, Question $question, EntityManagerInterface $entityManager, SessionRepository $sessionRepository): Response
    {
        $session = $sessionRepository->find($sessionId);
        if ($session && $question->getSession() === $session && $question->isPending() && !$session->isClosed()) {
            $question->setDisabled(!$question->isDisabled());
            $entityManager->flush();
            $this->addFlash('success', $question->isDisabled() ? 'Question désactivée.' : 'Question réactivée.');
        }

        return $this->redirectToRoute('admin_session_show', ['id' => $sessionId]);
    }
}
