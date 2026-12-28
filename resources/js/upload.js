/**
 * Sends one file from the browser to storage and has Lakeview make a Video from it. This
 * module knows neither Filament nor Livewire: `server` makes the calls that need the token.
 *
 * Each call of `server` resolves to `{ ok: true, ... }` or `{ ok: false, reason, message, cause }`:
 *
 * - `start({ name, size, lastChanged })` gives `{ reference, partSize, parts: [{ number, url }] }`.
 * - `resume({ reference })` gives `{ partSize, parts }` with only the parts that are missing.
 * - `finish({ reference })` makes the Video and gives `{ videoId }`. It is safe to repeat: one upload gives one Video.
 * - `cancel({ reference })` ends the upload in Lakeview.
 * - `explainRefusedSite()` always answers `ok: false`, with the texts for that problem.
 */
export class Upload {
    /**
     * Lakeview's name for the upload, sealed by the server. Null when there is nothing to resume.
     * With the `reference` of an earlier upload of the same file, only its missing parts are sent.
     */
    reference = null

    constructor(
        file,
        {
            server,
            reference = null,
            onStarted = () => {},
            onProgress = () => {},
            onFinishing = () => {},
        },
    ) {
        this.file = file
        this.server = server
        this.reference = reference
        this.onStarted = onStarted
        this.onProgress = onProgress
        this.onFinishing = onFinishing
        this.stopping = new AbortController()
    }

    /**
     * Resolves to `{ videoId }`. Rejects with an `UploadError`, or with another error when the server did not answer.
     * Call it again after that: it then sends only the parts that are missing.
     */
    async run() {
        try {
            const { partSize, parts } = await (this.reference ? this.resume() : this.start())
            this.stopping.signal.throwIfAborted()

            this.partSize = partSize
            this.takeAddresses(parts)
            await this.sendParts(parts.map((part) => part.number))

            this.onFinishing()
            return await this.askUntilDone(() => this.server.finish({ reference: this.reference }))
        } catch (error) {
            if (['ended', 'not_accepted'].includes(error.reason)) this.reference = null
            throw error
        }
    }

    /** Stops sending. Lakeview keeps the parts that it has. */
    stop() {
        this.stopping.abort()
    }

    async cancel() {
        this.stop()
        // The answer to `start` can still be on its way.
        await this.starting?.catch(() => {})
        if (this.reference) await ask(() => this.server.cancel({ reference: this.reference }))
    }

    start() {
        const { name, size, lastModified: lastChanged } = this.file
        this.starting = ask(() => this.server.start({ name, size, lastChanged })).then((answer) => {
            this.reference = answer.reference
            this.onStarted(answer.reference)
            return answer
        })
        return this.starting
    }

    resume() {
        return this.askUntilDone(() => this.server.resume({ reference: this.reference }))
    }

    takeAddresses(parts) {
        this.addresses = new Map(parts.map(({ number, url }) => [number, url]))
    }

    async sendParts(numbers) {
        const waiting = [...numbers]
        const missing = numbers.reduce((sum, number) => sum + this.blobOf(number).size, 0)
        this.stored = this.file.size - missing
        this.onTheWay = new Map()
        this.refusedSite = null
        this.reportProgress()

        // The first part that fails stops the other ones.
        const failure = new AbortController()
        const signal = AbortSignal.any([failure.signal, this.stopping.signal])
        const sendNext = async () => {
            while (waiting.length > 0) await this.sendPart(waiting.shift(), signal)
        }

        try {
            await Promise.all(Array.from({ length: PARTS_AT_ONCE }, sendNext))
        } catch (error) {
            failure.abort()
            this.stopping.signal.throwIfAborted()
            throw error
        }
    }

    async sendPart(number, signal) {
        const blob = this.blobOf(number)
        let hasNewAddress = false

        for (let tries = 0; ;) {
            const url = this.addresses.get(number)
            // Without a new address, storage already had the part.
            const status = url ? await this.put(url, number, blob, signal) : 200

            if (status >= 200 && status < 300) {
                this.onTheWay.delete(number)
                this.stored += blob.size
                return this.reportProgress()
            }

            this.onTheWay.delete(number)
            this.reportProgress()

            if (status === 403 && !hasNewAddress) {
                hasNewAddress = true
                if (this.addresses.get(number) === url) await this.renewAddresses()
                continue
            }
            // The browser does not say why it got no answer. One drop can be the connection.
            if (status === 0 && tries > 0 && (await this.isSiteRefused(url))) {
                this.refusedSite ??= ask(() => this.server.explainRefusedSite())
                await this.refusedSite
            }

            const canWorkLater = status === 0 || status === 429 || status >= 500
            if (!canWorkLater || tries === WAITS.length) {
                throw new UploadError('storage', `Storage answered ${status || 'nothing'}.`)
            }
            await wait(WAITS[tries++], signal)
        }
    }

    async put(url, number, blob, signal) {
        const status = await put(url, blob, signal, (sent) => {
            this.onTheWay.set(number, sent)
            this.reportProgress()
        })
        if (status > 0) this.hasStorageAnswered = true
        return status
    }

    /** Several parts can meet an old address at the same time: they share one call. */
    renewAddresses() {
        this.renewal ??= this.resume()
            .then(({ parts }) => this.takeAddresses(parts))
            .finally(() => (this.renewal = null))
        return this.renewal
    }

    /** True when storage can be reached, but the browser never lets this site read an answer. */
    async isSiteRefused(url) {
        if (this.hasStorageAnswered) return false
        try {
            await fetch(url, { method: 'HEAD', mode: 'no-cors', credentials: 'omit' })
            return true
        } catch {
            return false
        }
    }

    /** Asks again when the answer was lost, or when Lakeview is not ready yet. */
    async askUntilDone(call) {
        for (let tries = 0; ; tries++) {
            try {
                return await ask(call)
            } catch (error) {
                const isFinal = error instanceof UploadError && error.reason !== 'not_yet'
                if (isFinal || tries === WAITS.length) throw error
            }
            await wait(WAITS[tries], this.stopping.signal)
        }
    }

    blobOf(number) {
        const start = (number - 1) * this.partSize
        return this.file.slice(start, start + this.partSize)
    }

    reportProgress() {
        const onTheWay = [...this.onTheWay.values()].reduce((sum, sent) => sum + sent, 0)
        this.onProgress(this.stored + onTheWay)
    }
}

/** `reason` is the one of the server, or `storage` when storage did not take a part. */
export class UploadError extends Error {
    constructor(reason, message = '', cause = undefined) {
        super(message, { cause })
        this.reason = reason
    }
}

const PARTS_AT_ONCE = 4

/** The time before each new try. After the last one, the person decides. */
const WAITS = [1000, 2000, 4000, 8000]

async function ask(call) {
    const answer = await call()
    if (!answer?.ok) {
        // No answer at all means that the server does not know the field any more.
        throw new UploadError(answer?.reason ?? 'refused', answer?.message, answer?.cause)
    }
    return answer
}

/**
 * Resolves to the status of the answer, or to 0 without an answer. `fetch` cannot tell how
 * much was sent. A signed address accepts no other headers and no cookie.
 */
function put(url, blob, signal, onSent) {
    return new Promise((resolve, reject) => {
        signal.throwIfAborted()
        const request = new XMLHttpRequest()
        const abort = () => request.abort()
        request.open('PUT', url)
        request.upload.onprogress = (event) => onSent(event.loaded)
        request.onloadend = () => {
            signal.removeEventListener('abort', abort)
            signal.aborted ? reject(signal.reason) : resolve(request.status)
        }
        signal.addEventListener('abort', abort)
        request.send(blob)
    })
}

async function wait(time, signal) {
    signal.throwIfAborted()
    await new Promise((resolve) => {
        const timer = setTimeout(resolve, time)
        signal.addEventListener('abort', () => (clearTimeout(timer), resolve()), { once: true })
    })
    signal.throwIfAborted()
}
