import { Controller } from '@hotwired/stimulus';

/*
 * Copia un texto al portapapeles: data-clipboard-text-value lleva el texto y
 * el destino "status" muestra el resultado.
 */
export default class extends Controller {
    static targets = ['status'];
    static values = { text: String };

    async copy() {
        try {
            await navigator.clipboard.writeText(this.textValue);
            this.report('Copiado');
        } catch {
            this.report('No se pudo copiar: selecciónalo y cópialo a mano');
        }
    }

    report(message) {
        if (this.hasStatusTarget) {
            this.statusTarget.textContent = message;
        }
    }
}
