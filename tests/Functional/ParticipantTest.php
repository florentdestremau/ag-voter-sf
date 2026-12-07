<?php

namespace App\Tests\Functional;

use App\Entity\Choice;
use App\Entity\Participant;
use App\Entity\Question;
use App\Entity\Session;
use App\Entity\Vote;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

final class ParticipantTest extends WebTestCase
{
    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    /** Confirme le lien personnel sur l'appareil du client (comme le fait la personne en cliquant « Oui, c'est moi »). */
    private function confirm(KernelBrowser $kernelBrowser, string $participantToken): void
    {
        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$participantToken.'/confirm');
    }

    /**
     * Crée une session active avec une question active.
     *
     * @return array{0: string, 1: string, 2: int, 3: int, 4: int}
     */
    private function setupActiveVotingSession(): array
    {
        $em = $this->em();

        $session = new Session();
        $session->setName('Session active');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('Approuvez-vous ?');
        $question->setStatus(Question::STATUS_ACTIVE);

        $choicePour = new Choice()->setText('Pour')->setOrderIndex(0);
        $choiceContre = new Choice()->setText('Contre')->setOrderIndex(1);
        $question->addChoice($choicePour);
        $question->addChoice($choiceContre);

        $em->persist($question);

        $participant = new Participant();
        $participant->setName('Votant Test');
        $participant->setSession($session);

        $em->persist($participant);

        $em->flush();
        $em->clear();
        $this->assertNotNull($choicePour->getId());
        $this->assertNotNull($choiceContre->getId());
        $this->assertNotNull($question->getId());

        return [
            $session->getToken(),
            $participant->getToken(),
            $choicePour->getId(),
            $choiceContre->getId(),
            $question->getId(),
        ];
    }

    // -------------------------------------------------------------------------
    // Rejoindre
    // -------------------------------------------------------------------------

    public function testJoinPageLoads(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session join');

        $em->persist($session);
        $em->flush();

        $token = $session->getToken();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_GET, '/s/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h2', 'Session join');
    }

    public function testJoinByPickingNameClaimsItAndRedirects(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session join valid');

        $participant = new Participant();
        $participant->setName('Jean Dupont');
        $participant->setSession($session);

        $em->persist($session);
        $em->persist($participant);
        $em->flush();

        $token = $session->getToken();
        $pid = $participant->getId();
        $pToken = $participant->getToken();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_GET, '/s/'.$token);
        $this->assertSelectorTextContains('body', 'Jean Dupont');

        $kernelBrowser->request(Request::METHOD_POST, '/s/'.$token, ['participant' => $pid]);
        $this->assertResponseRedirects('/p/'.$pToken);

        $fresh = $em->find(Participant::class, $pid);
        $this->assertInstanceOf(Participant::class, $fresh);
        $this->assertTrue($fresh->isClaimed());

        // Retour sur le lien de partage depuis le même appareil : redirection automatique, sans reprendre de nom.
        $kernelBrowser->request(Request::METHOD_GET, '/s/'.$token);
        $this->assertResponseRedirects('/p/'.$pToken);
    }

    public function testCannotClaimAnAlreadyClaimedName(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session nom pris');

        $participant = new Participant();
        $participant->setName('Marie Curie');
        $participant->setSession($session);
        $participant->claim();

        $em->persist($session);
        $em->persist($participant);
        $em->flush();

        $token = $session->getToken();
        $pid = $participant->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, '/s/'.$token, ['participant' => $pid]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.alert-danger', 'Marie Curie');
    }

    public function testCannotClaimParticipantOfAnotherSession(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $sessionA = new Session();
        $sessionA->setName('Session A');

        $sessionB = new Session();
        $sessionB->setName('Session B');

        $participant = new Participant();
        $participant->setName('Autre Session');
        $participant->setSession($sessionB);

        $em->persist($sessionA);
        $em->persist($sessionB);
        $em->persist($participant);
        $em->flush();

        $tokenA = $sessionA->getToken();
        $pid = $participant->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, '/s/'.$tokenA, ['participant' => $pid]);
        $this->assertSelectorExists('.alert-danger');
        $fresh = $em->find(Participant::class, $pid);
        $this->assertInstanceOf(Participant::class, $fresh);
        $this->assertFalse($fresh->isClaimed());
    }

    public function testJoinWithoutChoosingShowsError(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session short name');

        $em->persist($session);
        $em->flush();

        $token = $session->getToken();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, '/s/'.$token, ['participant' => '']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.alert-danger', 'dans la liste');
    }

    public function testJoinClosedSessionShowsClosedPage(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session fermée');
        $session->setStatus(Session::STATUS_CLOSED);

        $em->persist($session);
        $em->flush();

        $token = $session->getToken();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_GET, '/s/'.$token);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'terminée');
    }

    public function testJoinInvalidTokenReturns404(): void
    {
        $kernelBrowser = self::createClient();
        $kernelBrowser->request(Request::METHOD_GET, '/s/tokeninexistant000000000000000000');
        $this->assertResponseStatusCodeSame(404);
    }

    // -------------------------------------------------------------------------
    // Page de vote
    // -------------------------------------------------------------------------

    public function testVotePageShowsWaitingRoomForPendingSession(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session attente');

        $em->persist($session);

        $participant = new Participant();
        $participant->setName('Test User');
        $participant->setSession($session);

        $em->persist($participant);
        $em->flush();

        $pToken = $participant->getToken();
        $em->clear();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$pToken);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'attente');
    }

    public function testVotePageShowsActiveQuestion(): void
    {
        $kernelBrowser = self::createClient();
        [, $pToken] = $this->setupActiveVotingSession();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$pToken);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Approuvez-vous ?');
        $this->assertSelectorTextContains('body', 'Pour');
        $this->assertSelectorTextContains('body', 'Contre');
    }

    public function testVotePageShowsAlreadyVotedMessage(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        [, $pToken, $choicePourId, , $questionId] = $this->setupActiveVotingSession();

        // Ajouter le vote directement en BDD
        $participant = $em->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $question = $em->find(Question::class, $questionId);
        $choice = $em->find(Choice::class, $choicePourId);
        $this->assertInstanceOf(Participant::class, $participant);
        $this->assertInstanceOf(Question::class, $question);
        $this->assertInstanceOf(Choice::class, $choice);

        $vote = new Vote();
        $vote->setParticipant($participant);
        $vote->setQuestion($question);
        $vote->setChoice($choice);

        $em->persist($vote);
        $em->flush();
        $em->clear();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$pToken);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'déjà voté');
    }

    public function testVotePageShowsResultsForClosedQuestion(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session résultats');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('Question avec résultats');
        $question->setStatus(Question::STATUS_CLOSED);

        $choicePour = new Choice()->setText('Pour')->setOrderIndex(0);
        $question->addChoice($choicePour);
        $question->addChoice(new Choice()->setText('Contre')->setOrderIndex(1));

        $em->persist($question);

        $participant = new Participant();
        $participant->setName('Lecteur');
        $participant->setSession($session);

        $em->persist($participant);

        $vote = new Vote();
        $vote->setParticipant($participant);
        $vote->setQuestion($question);
        $vote->setChoice($choicePour);

        $em->persist($vote);

        $em->flush();

        $pToken = $participant->getToken();
        $em->clear();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$pToken);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Question avec résultats');
        $this->assertSelectorTextContains('body', 'Résultats');
    }

    /**
     * Ferme une question avec les votes donnés (texte du choix, commentaire libre) et renvoie le token d'un votant confirmé.
     *
     * @param list<array{0: string, 1: ?string}> $ballots
     */
    private function closedQuestionWithVotes(KernelBrowser $kernelBrowser, array $ballots): string
    {
        $em = $this->em();
        $session = new Session();
        $session->setName('Session révélation');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('Election du président');
        $question->setStatus(Question::STATUS_CLOSED);

        $choices = [];
        foreach (['Jacky', 'Autre'] as $i => $label) {
            $choices[$label] = new Choice()->setText($label)->setOrderIndex($i)->setAllowFreeText('Autre' === $label);
            $question->addChoice($choices[$label]);
        }

        $em->persist($question);

        $token = '';
        foreach ($ballots as $i => [$label, $freeText]) {
            $participant = new Participant();
            $participant->setName('Votant '.$i);
            $participant->setSession($session);

            $em->persist($participant);

            $vote = new Vote();
            $vote->setParticipant($participant);
            $vote->setQuestion($question);
            $vote->setChoice($choices[$label]);
            $vote->setFreeText($freeText);

            $em->persist($vote);
            $token = $participant->getToken();
        }

        $em->flush();
        $em->clear();
        $this->confirm($kernelBrowser, $token);

        return $token;
    }

    public function testClosedQuestionCarriesAResultsRevealWithTheLeader(): void
    {
        $kernelBrowser = self::createClient();
        $token = $this->closedQuestionWithVotes($kernelBrowser, [['Jacky', null], ['Jacky', null], ['Autre', 'Marie']]);

        // Page complète et cadre rechargé par Mercure : les deux portent la révélation.
        foreach (['/p/'.$token, '/p/'.$token.'/status'] as $uri) {
            $kernelBrowser->request(Request::METHOD_GET, $uri);
            $this->assertResponseIsSuccessful();
            $html = (string) $kernelBrowser->getResponse()->getContent();

            $this->assertStringContainsString('data-controller="results-reveal"', $html);
            $this->assertStringContainsString('data-results-reveal-storage-key-value="ag-voter:closed-seen:'.$token.'"', $html);
            $this->assertMatchesRegularExpression('/<template data-results-reveal-target="result" data-question-id="\d+" data-total="3">/', $html);
            $this->assertMatchesRegularExpression('/bi-trophy-fill"><\/i>\s*<span>Jacky<\/span>/', $html);
            $this->assertStringContainsString('en tête avec 2 voix sur 3', $html);
            // L'écran reste affiché jusqu'à ce que le répondant appuie sur « OK ».
            $this->assertMatchesRegularExpression('/<button type="button"[^>]*data-results-reveal-close[^>]*>OK<\/button>/', $html);
        }
    }

    public function testResultsRevealShowsATie(): void
    {
        $kernelBrowser = self::createClient();
        $token = $this->closedQuestionWithVotes($kernelBrowser, [['Jacky', null], ['Autre', 'Marie']]);

        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$token.'/status');
        $html = (string) $kernelBrowser->getResponse()->getContent();
        $this->assertStringContainsString('<span>Égalité</span>', $html);
        $this->assertStringContainsString('Jacky · Autre', $html);
    }

    public function testFreeTextsAppearUnderTheirChoiceOnFirstPageLoad(): void
    {
        $kernelBrowser = self::createClient();
        $token = $this->closedQuestionWithVotes($kernelBrowser, [['Jacky', null], ['Autre', 'Marie']]);

        // La page complète (pas seulement le cadre rechargé) range les commentaires sous le bon choix.
        $crawler = $kernelBrowser->request(Request::METHOD_GET, '/p/'.$token);
        $rows = $crawler->filter('.card-body .mb-2.mt-1');
        $this->assertCount(2, $rows);
        $this->assertStringNotContainsString('Marie', $rows->eq(0)->text());
        $this->assertStringContainsString('Autre', $rows->eq(1)->text());
        $this->assertStringContainsString('Marie', $rows->eq(1)->text());
    }

    // -------------------------------------------------------------------------
    // Vote
    // -------------------------------------------------------------------------

    public function testSubmitVote(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        [, $pToken, $choicePourId, , $questionId] = $this->setupActiveVotingSession();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/submit-vote', [
            'choice_id' => $choicePourId,
        ]);
        $this->assertResponseRedirects('/p/'.$pToken);

        $participant = $em->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $this->assertInstanceOf(Participant::class, $participant);
        $vote = $em->getRepository(Vote::class)->findOneBy([
            'participant' => $participant,
            'question' => $em->find(Question::class, $questionId),
        ]);
        $this->assertInstanceOf(Vote::class, $vote);
        $this->assertSame($choicePourId, $vote->getChoice()->getId());
    }

    public function testCannotVoteTwiceOnSameQuestion(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        [, $pToken, $choicePourId, $choiceContreId, $questionId] = $this->setupActiveVotingSession();

        // Premier vote (direct en BDD)
        $participant = $em->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $question = $em->find(Question::class, $questionId);
        $this->assertInstanceOf(Participant::class, $participant);
        $this->assertInstanceOf(Question::class, $question);
        $vote = new Vote();
        $vote->setParticipant($participant);
        $vote->setQuestion($question);

        $choice = $em->find(Choice::class, $choicePourId);
        $this->assertInstanceOf(Choice::class, $choice);
        $vote->setChoice($choice);
        $em->persist($vote);
        $em->flush();
        $em->clear();

        // Tentative de second vote via HTTP
        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/submit-vote', [
            'choice_id' => $choiceContreId,
        ]);
        $this->assertResponseRedirects('/p/'.$pToken);

        // Toujours un seul vote, toujours "Pour"
        $participant = $em->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $votes = $em->getRepository(Vote::class)->findBy(['participant' => $participant]);
        $this->assertCount(1, $votes);
        $this->assertSame($choicePourId, $votes[0]->getChoice()->getId());
    }

    public function testCannotVoteOnInvalidChoice(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        [, $pToken] = $this->setupActiveVotingSession();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/submit-vote', ['choice_id' => 99999]);
        $this->assertResponseRedirects('/p/'.$pToken);

        $participant = $em->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $this->assertCount(0, $em->getRepository(Vote::class)->findBy(['participant' => $participant]));
    }

    public function testCannotVoteWhenNoActiveQuestion(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session sans question active');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);

        $participant = new Participant();
        $participant->setName('Votant sans question');
        $participant->setSession($session);

        $em->persist($participant);
        $em->flush();

        $pToken = $participant->getToken();
        $em->clear();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/submit-vote', ['choice_id' => 1]);
        $this->assertResponseRedirects('/p/'.$pToken);

        $participant = $em->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $this->assertCount(0, $em->getRepository(Vote::class)->findBy(['participant' => $participant]));
    }

    // -------------------------------------------------------------------------
    // Quitter
    // -------------------------------------------------------------------------

    public function testLeaveSession(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session leave');

        $em->persist($session);

        $participant = new Participant();
        $participant->setName('Partant');
        $participant->setSession($session);
        $participant->claim();

        $em->persist($participant);
        $em->flush();

        $pToken = $participant->getToken();
        $pid = $participant->getId();
        $sessionToken = $session->getToken();
        $em->clear();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/leave');
        $this->assertResponseRedirects('/s/'.$sessionToken);

        // Le participant reste dans la liste, seul son nom est libéré.
        $fresh = $em->find(Participant::class, $pid);
        $this->assertInstanceOf(Participant::class, $fresh);
        $this->assertFalse($fresh->isClaimed());
    }

    // -------------------------------------------------------------------------
    // Frame de statut
    // -------------------------------------------------------------------------

    public function testStatusFrameReturns200(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session frame');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);

        $participant = new Participant();
        $participant->setName('Frameur');
        $participant->setSession($session);

        $em->persist($participant);
        $em->flush();

        $pToken = $participant->getToken();
        $em->clear();

        $this->confirm($kernelBrowser, $pToken);
        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$pToken.'/status');
        $this->assertResponseIsSuccessful();
    }

    // -------------------------------------------------------------------------
    // Accès : un lien personnel seul ne donne aucun droit sans confirmation de l'appareil
    // -------------------------------------------------------------------------

    public function testOpeningAPersonalLinkOnlyAsksForConfirmationAndNeverClaims(): void
    {
        $kernelBrowser = self::createClient();
        [, $pToken] = $this->setupActiveVotingSession();

        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$pToken);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="confirm-name"]', 'Votant Test');
        $this->assertSelectorNotExists('form[action$="/submit-vote"]');
        $participant = $this->em()->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $this->assertInstanceOf(Participant::class, $participant);
        $this->assertFalse($participant->isClaimed(), 'Un simple GET (aperçu de lien, antivirus) ne doit jamais prendre le nom.');
    }

    public function testConfirmingClaimsTheNameAndUnlocksVoting(): void
    {
        $kernelBrowser = self::createClient();
        [, $pToken] = $this->setupActiveVotingSession();

        $this->confirm($kernelBrowser, $pToken);
        $this->assertResponseRedirects('/p/'.$pToken);
        $kernelBrowser->followRedirect();

        $this->assertSelectorExists('form[action$="/submit-vote"]');
        $participant = $this->em()->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $this->assertInstanceOf(Participant::class, $participant);
        $this->assertTrue($participant->isClaimed());
    }

    public function testVotingWithoutHavingConfirmedTheLinkIsRejected(): void
    {
        $kernelBrowser = self::createClient();
        [, $pToken, $choicePour] = $this->setupActiveVotingSession();

        // Un tiers qui connaît le lien (fuite, capture d'écran) mais n'a pas confirmé sur son appareil.
        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/submit-vote', ['choice_id' => $choicePour]);

        $this->assertResponseRedirects('/p/'.$pToken);
        $participant = $this->em()->getRepository(Participant::class)->findOneBy(['token' => $pToken]);
        $this->assertInstanceOf(Participant::class, $participant);
        $this->assertCount(0, $participant->getVotes(), 'Aucun vote ne doit être enregistré.');
    }

    public function testLeavingWithoutHavingConfirmedTheLinkDoesNotReleaseTheName(): void
    {
        $kernelBrowser = self::createClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session quitter sans lien');

        $participant = new Participant();
        $participant->setName('Titulaire');
        $participant->setSession($session);
        $participant->claim();

        $em->persist($session);
        $em->persist($participant);
        $em->flush();

        $pToken = $participant->getToken();
        $pid = $participant->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/leave');

        $this->assertResponseRedirects('/p/'.$pToken);
        $fresh = $em->find(Participant::class, $pid);
        $this->assertInstanceOf(Participant::class, $fresh);
        $this->assertTrue($fresh->isClaimed(), 'Un tiers ne doit pas pouvoir éjecter le titulaire.');
        $this->assertSame($pToken, $fresh->getToken());
    }

    public function testTheOwnerCanTakeBackTheirNameOnAnotherDevice(): void
    {
        $kernelBrowser = self::createClient();
        [, $pToken] = $this->setupActiveVotingSession();
        $this->confirm($kernelBrowser, $pToken);

        // Deuxième appareil : nouveau client, même lien personnel, confirmation explicite.
        $kernelBrowser->restart();
        $second = $kernelBrowser;
        $second->request(Request::METHOD_GET, '/p/'.$pToken);
        $this->assertSelectorTextContains('body', 'déjà utilisé sur un autre appareil');
        $second->request(Request::METHOD_POST, '/p/'.$pToken.'/confirm');
        $this->assertResponseRedirects('/p/'.$pToken);
    }

    public function testLeavingRevokesThePersonalLink(): void
    {
        $kernelBrowser = self::createClient();
        [, $pToken] = $this->setupActiveVotingSession();
        $this->confirm($kernelBrowser, $pToken);

        $kernelBrowser->request(Request::METHOD_POST, '/p/'.$pToken.'/leave');
        $kernelBrowser->request(Request::METHOD_GET, '/p/'.$pToken);

        $this->assertResponseStatusCodeSame(404);
    }
}
