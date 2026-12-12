import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

const STOPPED_LABEL = 'Generación detenida';
const CONNECTION_LOST = 'Se ha perdido la conexión con el servidor.';
// Tras detener una respuesta o perder la conexión, el servidor tarda hasta un
// latido (1 s) en enterarse; hasta entonces responde 409 a la siguiente.
const STOP_GRACE_MS = 5000;

/*
 * Envía la pregunta con fetch y pinta los eventos SSE: start, sources, token
 * y, al final, done o error. EventSource no sirve porque solo hace GET.
 *
 * Regla de seguridad: el texto del modelo (token) se escribe con textContent.
 * innerHTML solo recibe HTML que el servidor ya ha escapado o saneado.
 */
export default class extends Controller {
    static targets = ['sidebar', 'title', 'department', 'thread', 'welcome', 'form', 'input', 'submit', 'stop', 'questionTemplate', 'answerTemplate', 'errorTemplate'];
    static values = { url: String, csrfToken: String, conversationId: String };

    connect() {
        this.scrollToEnd();
    }

    disconnect() {
        this.stop();
    }

    sendWithEnter(event) {
        // isComposing: Intro también confirma tildes y otros caracteres compuestos.
        if (event.shiftKey || event.isComposing) {
            return;
        }
        event.preventDefault();
        this.formTarget.requestSubmit();
    }

    send(event) {
        event.preventDefault();
        const question = this.inputTarget.value.trim();
        if ('' === question || this.abortController) {
            return;
        }
        this.inputTarget.value = '';
        this.ask(question);
    }

    retry(event) {
        if (this.abortController) {
            return;
        }
        const answer = event.target.closest('.message');
        const question = answer.previousElementSibling;
        const text = question.querySelector('[data-chat-stream-question]').textContent;
        // Si el servidor no llegó a guardar la pregunta, la nueva la sustituye.
        if ('unsaved' in answer.dataset) {
            question.remove();
            answer.remove();
        }
        this.ask(text);
    }

    stop() {
        if (this.abortController) {
            this.stoppedAt = Date.now();
            this.abortController.abort();
        }
    }

    async ask(text) {
        const abortController = this.abortController = new AbortController();
        this.setBusy(true);
        if (this.hasWelcomeTarget) {
            this.welcomeTarget.remove();
        }

        const question = this.append(this.questionTemplateTarget);
        question.querySelector('[data-chat-stream-question]').textContent = text;
        const answer = this.append(this.answerTemplateTarget);
        answer.dataset.unsaved = '';
        this.setStatus(answer, 'Buscando en la documentación…');
        this.scrollToEnd();

        try {
            const response = await this.request(text, abortController.signal);
            if (response.ok && response.headers.get('Content-Type')?.startsWith('text/event-stream')) {
                await this.read(response, answer);
            } else {
                this.showError(answer, await this.errorMessage(response));
            }
        } catch {
            if (abortController.signal.aborted) {
                this.setStatus(answer, STOPPED_LABEL);
            } else {
                this.showConnectionLost(answer);
            }
        } finally {
            this.abortController = null;
            this.setBusy(false);
        }
    }

    async request(question, signal) {
        for (;;) {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream', 'X-CSRF-Token': this.csrfTokenValue },
                body: JSON.stringify({
                    question,
                    conversationId: this.conversationIdValue || null,
                    departmentId: (this.hasDepartmentTarget && this.departmentTarget.value) || null,
                }),
                // Sin sesión, la respuesta es una redirección al login.
                redirect: 'manual',
                signal,
            });
            if (409 !== response.status || Date.now() - (this.stoppedAt ?? 0) > STOP_GRACE_MS) {
                return response;
            }
            await new Promise((resolve) => setTimeout(resolve, 1000));
            signal.throwIfAborted();
        }
    }

    async read(response, answer) {
        const reader = response.body.pipeThrough(new TextDecoderStream()).getReader();
        let buffer = '';
        let isFinished = false;
        for (;;) {
            const { done, value } = await reader.read();
            if (done) {
                break;
            }
            buffer += value;
            const blocks = buffer.split('\n\n');
            buffer = blocks.pop();
            for (const block of blocks) {
                const event = this.parse(block);
                if (event) {
                    isFinished = this.handle(event, answer) || isFinished;
                }
            }
        }
        if (!isFinished) {
            this.showConnectionLost(answer);
        }
    }

    /* Los latidos son comentarios SSE (": ping"), sin campo data. */
    parse(block) {
        const lines = block.split('\n');
        const field = (name) => lines.filter((line) => line.startsWith(`${name}: `)).map((line) => line.slice(name.length + 2)).join('\n');
        const data = field('data');

        return '' === data ? null : { type: field('event'), data: JSON.parse(data) };
    }

    /* Devuelve true si el evento cierra la respuesta. */
    handle({ type, data }, answer) {
        const isAtEnd = this.isAtEnd();
        switch (type) {
            case 'start':
                delete answer.dataset.unsaved;
                this.openConversation(data);
                break;
            case 'sources':
                this.part(answer, 'sources').innerHTML = data.html;
                if (data.count > 0) {
                    this.setStatus(answer, 'Redactando la respuesta…');
                }
                break;
            case 'token':
                this.part(answer, 'draft').textContent += data.text;
                break;
            case 'done':
                answer.innerHTML = data.html;
                answer.dataset.status = data.status;
                break;
            case 'error':
                if (data.html) {
                    answer.innerHTML = data.html;
                    answer.dataset.status = 'failed';
                } else {
                    this.showError(answer, data.message);
                }
                break;
        }
        if (isAtEnd) {
            this.scrollToEnd();
        }

        return 'done' === type || 'error' === type;
    }

    async openConversation({ conversationId: id, title, url }) {
        if (!this.conversationIdValue) {
            this.conversationIdValue = id;
            this.titleTarget.textContent = title;
            // Se conserva history.state, donde Turbo guarda sus datos.
            history.replaceState(history.state, '', url);
        }
        if (this.hasSidebarTarget) {
            const sidebar = await getComponent(this.sidebarTarget);
            sidebar.set('currentId', id);
            sidebar.render();
        }
    }

    showConnectionLost(answer) {
        this.stoppedAt = Date.now();
        this.showError(answer, CONNECTION_LOST);
    }

    /* Conserva las fuentes y el texto que ya hubiera. */
    showError(answer, message) {
        this.part(answer, 'status').replaceChildren(this.errorTemplateTarget.content.cloneNode(true));
        answer.querySelector('[role="alert"]').textContent = message;
        answer.dataset.status = 'failed';
    }

    async errorMessage(response) {
        if ('opaqueredirect' === response.type) {
            return 'La sesión ha caducado. Recarga la página para volver a entrar.';
        }
        try {
            const { message } = await response.json();
            if ('string' === typeof message) {
                return message;
            }
        } catch {
            // La respuesta no es JSON: vale el mensaje general.
        }

        return 422 === response.status ? 'La pregunta no es válida.' : 'No se ha podido enviar la pregunta.';
    }

    append(template) {
        this.threadTarget.append(template.content.cloneNode(true));

        return this.threadTarget.lastElementChild;
    }

    part(answer, name) {
        return answer.querySelector(`[data-part="${name}"]`);
    }

    setStatus(answer, text) {
        this.part(answer, 'status').textContent = text;
    }

    setBusy(isBusy) {
        if (!this.hasFormTarget) {
            return;
        }
        this.submitTarget.disabled = isBusy;
        this.submitTarget.hidden = isBusy;
        this.stopTarget.hidden = !isBusy;
        if (!isBusy) {
            this.inputTarget.focus({ preventScroll: true });
        }
    }

    isAtEnd() {
        return this.threadTarget.scrollHeight - this.threadTarget.scrollTop - this.threadTarget.clientHeight < 80;
    }

    scrollToEnd() {
        this.threadTarget.scrollTop = this.threadTarget.scrollHeight;
    }
}
