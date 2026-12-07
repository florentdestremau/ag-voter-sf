<?php

namespace App\Controller\Admin;

use App\Entity\Question;
use App\Repository\SessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/** Échange une question avec sa voisine du dessus ou du dessous, puis renumérote toute la session. */
class QuestionMoveController extends AbstractController
{
    #[Route('/admin/sessions/{sessionId}/questions/{id}/move/{direction}', name: 'admin_question_move', requirements: ['direction' => 'up|down'], methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function __invoke(int $sessionId, Question $question, string $direction, EntityManagerInterface $entityManager, SessionRepository $sessionRepository): Response
    {
        $session = $sessionRepository->find($sessionId);
        if (!$session || $question->getSession() !== $session || $session->isClosed()) {
            return $this->redirectToRoute('admin_session_show', ['id' => $sessionId]);
        }

        $questions = $session->getQuestions()->toArray();
        // Ordre affiché ; l'id départage d'éventuels orderIndex identiques (anciennes données).
        usort($questions, static fn (Question $a, Question $b): int => [$a->getOrderIndex(), $a->getId()] <=> [$b->getOrderIndex(), $b->getId()]);

        $position = array_search($question, $questions, true);
        $target = 'up' === $direction ? $position - 1 : $position + 1;
        if (false === $position || !isset($questions[$target])) {
            return $this->redirectToRoute('admin_session_show', ['id' => $sessionId]);
        }

        [$questions[$position], $questions[$target]] = [$questions[$target], $questions[$position]];
        foreach ($questions as $index => $q) {
            $q->setOrderIndex($index);
        }

        $entityManager->flush();

        return $this->redirectToRoute('admin_session_show', ['id' => $sessionId, '_fragment' => 'question-'.$question->getId()]);
    }
}
