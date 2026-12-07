<?php

namespace App\Service;

use App\Entity\Question;
use App\Entity\Session;
use App\Repository\VoteRepository;

/**
 * Résultats des questions fermées d'une session, tels que les voient les participants.
 */
final readonly class ClosedQuestionResults
{
    public function __construct(private VoteRepository $voteRepository)
    {
    }

    /**
     * @return array<int, array{question: Question, byChoice: array<int, int>, freeTexts: array<int, list<string>>, total: int, leaders: list<int>}>
     *                                                                                                                                               indexé par id de question, dans l'ordre des questions ; leaders : id du ou des choix arrivés en tête
     */
    public function forSession(Session $session): array
    {
        $results = [];
        foreach ($session->getQuestions() as $question) {
            if (!$question->isClosed()) {
                continue;
            }

            $byChoice = [];
            foreach ($this->voteRepository->getResultsForQuestion($question) as $row) {
                $byChoice[(int) $row['choice_id']] = (int) $row['count'];
            }

            $freeTexts = [];
            foreach ($this->voteRepository->getFreeTextsForQuestion($question) as $row) {
                $freeTexts[(int) $row['choice_id']][] = (string) $row['free_text'];
            }

            $max = [] === $byChoice ? 0 : max($byChoice);
            $leaders = 0 === $max ? [] : array_keys(array_filter($byChoice, static fn (int $count): bool => $count === $max));

            $results[(int) $question->getId()] = [
                'question' => $question,
                'byChoice' => $byChoice,
                'freeTexts' => $freeTexts,
                'total' => array_sum($byChoice),
                'leaders' => $leaders,
            ];
        }

        return $results;
    }
}
