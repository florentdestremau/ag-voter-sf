<?php

namespace App\Service;

use App\Entity\Participant;
use App\Entity\Session;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lie un appareil (session HTTP) à un participant d'une session.
 *
 * Le token du lien personnel seul ne suffit pas à agir : il faut en plus que l'appareil l'ait confirmé
 * (POST /p/{token}/confirm). Un lien libéré, retiré ou fuité ne permet donc pas de voter à la place de quelqu'un.
 */
class ParticipantAccess
{
    private const string PREFIX = 'participant_token_';

    public function key(Session $session): string
    {
        return self::PREFIX.$session->getToken();
    }

    /** Appareil lié à ce participant, et nom effectivement pris. */
    public function isAuthorized(Request $request, Participant $participant): bool
    {
        return $participant->isClaimed() && $this->isBound($request, $participant);
    }

    public function isBound(Request $request, Participant $participant): bool
    {
        return $request->getSession()->get($this->key($participant->getSession())) === $participant->getToken();
    }

    public function bind(Request $request, Participant $participant): void
    {
        $request->getSession()->set($this->key($participant->getSession()), $participant->getToken());
    }

    public function unbind(Request $request, Session $session): void
    {
        $request->getSession()->remove($this->key($session));
    }

    /** Token du participant lié à cet appareil pour la session donnée (null si aucun). */
    public function boundToken(Request $request, Session $session): ?string
    {
        $value = $request->getSession()->get($this->key($session));

        return \is_string($value) ? $value : null;
    }

    /** Retrouve le token de session dont cet appareil a gardé ce token de participant (lien révoqué ou participant retiré). */
    public function findSessionTokenFor(Request $request, string $participantToken): ?string
    {
        foreach ($request->getSession()->all() as $key => $value) {
            if (\is_string($key) && str_starts_with($key, self::PREFIX) && $value === $participantToken) {
                return substr($key, \strlen(self::PREFIX));
            }
        }

        return null;
    }
}
