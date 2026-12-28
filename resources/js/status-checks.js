const CHECK_EVERY = 5000
const LONGEST_WAIT = 60000

/**
 * Asks for the status of a Video, and again after a time until it is final. It waits while the
 * tab is hidden.
 *
 * `ask` resolves to the answer, or to null when the panel itself gave none. `onAnswer` gets it,
 * and returns true when no other check is necessary.
 */
export class StatusChecks {
    isNeeded = false
    timer = null
    latest = null
    // How many checks in a row got no answer from the panel itself.
    failures = 0

    constructor(ask, onAnswer) {
        this.ask = ask
        this.onAnswer = onAnswer
        this.onVisible = () => this.isNeeded && this.check()
        document.addEventListener('visibilitychange', this.onVisible)
    }

    start() {
        this.isNeeded = true
        this.failures = 0
        this.check()
    }

    stop() {
        this.isNeeded = false
        this.latest = null
        clearTimeout(this.timer)
    }

    destroy() {
        this.stop()
        document.removeEventListener('visibilitychange', this.onVisible)
    }

    async check() {
        clearTimeout(this.timer)
        const check = (this.latest = {})
        const isCurrent = () => this.latest === check && !document.hidden

        const answer = await inTurn(() => isCurrent() && this.ask())
        // A visible tab starts a new check.
        if (!isCurrent()) return
        if (this.onAnswer(answer)) return this.stop()

        this.failures = answer ? 0 : this.failures + 1
        const wait = CHECK_EVERY * 2 ** Math.max(this.failures - 1, 0)
        this.timer = setTimeout(() => this.check(), Math.min(wait, LONGEST_WAIT))
    }
}

let lastTurn = Promise.resolve()

/** The checks of all fields on the page run one after the other, so that many fields do not send many calls at once. */
function inTurn(work) {
    const turn = lastTurn.then(work)
    lastTurn = turn.catch(() => {})
    return turn
}
