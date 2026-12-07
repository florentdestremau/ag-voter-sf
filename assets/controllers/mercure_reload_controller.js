import { Controller } from '@hotwired/stimulus';

const RETRY_DELAY = 3000;

/**
 * Recharge le turbo-frame à chaque signal Mercure.
 *
 * Un signal émis pendant une coupure (déploiement, réseau mobile) est perdu : à la reconnexion,
 * on recharge donc une fois pour rattraper ce qui a pu changer entre-temps.
 */
export default class extends Controller {
    static values = { url: String };

    connect() {
        this.lost = false;
        this.open();
    }

    open() {
        this.eventSource = new EventSource(this.urlValue);
        this.eventSource.onmessage = () => this.element.reload();
        this.eventSource.onopen = () => {
            if (this.lost) {
                this.lost = false;
                this.element.reload();
            }
        };
        this.eventSource.onerror = () => {
            this.lost = true;
            // Le navigateur se reconnecte seul, sauf si le hub a répondu par une erreur (ex. 502 pendant la bascule).
            if (this.eventSource.readyState === EventSource.CLOSED) {
                this.eventSource.close();
                this.retry = setTimeout(() => this.open(), RETRY_DELAY);
            }
        };
    }

    disconnect() {
        clearTimeout(this.retry);
        this.eventSource?.close();
    }
}
