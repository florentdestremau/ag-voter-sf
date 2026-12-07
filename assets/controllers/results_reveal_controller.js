import { Controller } from '@hotwired/stimulus';
import confetti from 'canvas-confetti';

/* stimulusFetch: 'lazy' */

const SPARKLE_DURATION = 4000;
const GOLD = ['#FFD700', '#FFC107', '#FFE082', '#FFF8E1', '#F9A825'];

/**
 * Écran du répondant : quand une question vient de fermer, ses résultats s'affichent
 * en grand (barres animées, paillettes) jusqu'à ce que le répondant appuie sur « OK ».
 *
 * Le cadre est rechargé à chaque signal Mercure : on mémorise (sessionStorage) les questions
 * fermées déjà vues, pour ne révéler que celle qui vient de fermer, et jamais au premier affichage.
 */
export default class extends Controller {
    static targets = ['result'];
    static values = { storageKey: String };

    connect() {
        const closedIds = this.resultTargets.map((t) => t.dataset.questionId);
        const seen = this.readSeen();
        this.writeSeen(closedIds);

        if (seen === null) {
            return;
        }

        const fresh = this.resultTargets.filter((t) => !seen.includes(t.dataset.questionId));
        if (fresh.length > 0) {
            this.reveal(fresh[fresh.length - 1]);
        }
    }

    reveal(template) {
        document.querySelector('.results-reveal')?.remove();

        const overlay = template.content.firstElementChild.cloneNode(true);
        document.body.appendChild(overlay);

        const close = () => {
            this.stopSparkle();
            document.removeEventListener('keydown', onKey);
            overlay.classList.add('is-leaving');
            setTimeout(() => overlay.remove(), 400);
        };
        const onKey = (event) => event.key === 'Escape' && close();
        overlay.querySelector('[data-results-reveal-close]')?.addEventListener('click', close);
        document.addEventListener('keydown', onKey);

        requestAnimationFrame(() => {
            overlay.classList.add('is-visible');
            overlay.querySelector('[data-results-reveal-close]')?.focus();
            overlay.querySelectorAll('.results-reveal__fill').forEach((fill, i) => {
                fill.style.transitionDelay = `${300 + i * 120}ms`;
                fill.style.width = `${fill.dataset.pct}%`;
            });
        });

        if (Number(template.dataset.total) > 0 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            this.sparkle();
        }
    }

    sparkle() {
        const burst = (x, angle) => confetti({
            particleCount: 70, spread: 70, startVelocity: 55, angle, origin: { x, y: 0.75 },
            colors: GOLD, shapes: ['star', 'circle'], scalar: 0.9, zIndex: 2001,
        });
        burst(0.1, 60);
        burst(0.9, 120);

        // Pluie de paillettes dorées pendant les premières secondes
        const end = Date.now() + SPARKLE_DURATION;
        this.sparkling = true;
        const rain = () => {
            if (!this.sparkling) {
                return;
            }
            confetti({
                particleCount: 4, spread: 120, startVelocity: 12, gravity: 0.6, ticks: 260,
                origin: { x: Math.random(), y: -0.05 }, colors: GOLD, shapes: ['star'], scalar: 0.7, zIndex: 2001,
            });
            if (Date.now() < end) {
                requestAnimationFrame(rain);
            }
        };
        rain();
    }

    stopSparkle() {
        this.sparkling = false;
        confetti.reset();
    }

    readSeen() {
        try {
            const raw = sessionStorage.getItem(this.storageKeyValue);
            return raw === null ? null : JSON.parse(raw);
        } catch {
            return null;
        }
    }

    writeSeen(ids) {
        try {
            sessionStorage.setItem(this.storageKeyValue, JSON.stringify(ids));
        } catch {
            // Navigation privée stricte : pas de mémoire, pas de révélation.
        }
    }
}
