import { Controller } from '@hotwired/stimulus';

/*
 * Una respuesta con sus fuentes: la insignia [n] del texto abre, resalta y
 * muestra la tarjeta n de esa misma respuesta.
 */
export default class extends Controller {
    show({ params: { number } }) {
        const source = this.element.querySelector(`[data-citation-source="${Number(number)}"]`);
        if (!source) {
            return;
        }

        this.element.querySelectorAll('[data-citation-source]').forEach((other) => other.classList.toggle('is-highlighted', other === source));
        const excerpt = source.querySelector('details');
        if (excerpt) {
            excerpt.open = true;
        }
        source.focus({ preventScroll: true });
        source.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}
