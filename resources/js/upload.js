/**
 * Sends one file from the browser to storage and has Lakeview make a Video from it. This
 * module knows neither Filament nor Livewire: `server` makes the calls that need the token.
 *
 * Each call of `server` resolves to `{ ok: true, ... }` or `{ ok: false, reason, message }`:
 *
 * - `start({ name, size })` gives `{ reference, partSize, parts: [{ number, url }] }`.
 * - `finish({ reference })` makes the Video. It is safe to repeat: one upload gives one Video.
 *
 * Rejects with an `UploadError`, or with the signal's reason after an abort.
 */
export async function upload(file, { server, signal }) {
    const { reference, partSize, parts } = await ask(() =>
        server.start({ name: file.name, size: file.size }),
    )
    signal?.throwIfAborted()

    await sendParts(file, { parts, partSize, signal })

    await askUntilDone(() => server.finish({ reference }), signal)
}

/** `reason` is the one of the server, or `storage` when storage did not take a part. */
export class UploadError extends Error {
    constructor(reason, message = '', options = {}) {
        super(message, options)
        this.reason = reason
    }
}

const PARTS_AT_ONCE = 4

async function sendParts(file, { parts, partSize, signal }) {
    const waiting = [...parts]
    // The first part that fails stops the other ones.
    const failure = new AbortController()
    const signals = AbortSignal.any([failure.signal, signal].filter(Boolean))

    const sendNext = async () => {
        while (waiting.length > 0) {
            const { number, url } = waiting.shift()
            const start = (number - 1) * partSize
            await sendPart(url, file.slice(start, start + partSize), signals)
        }
    }

    try {
        await Promise.all(Array.from({ length: PARTS_AT_ONCE }, sendNext))
    } catch (error) {
        failure.abort()
        signal?.throwIfAborted()
        throw error
    }
}

async function sendPart(url, blob, signal) {
    let response
    try {
        // A signed address accepts no other headers, and a cookie or token must not go there.
        response = await fetch(url, { method: 'PUT', body: blob, credentials: 'omit', signal })
    } catch (cause) {
        throw new UploadError('storage', 'Storage did not answer.', { cause })
    }
    if (!response.ok) {
        throw new UploadError('storage', `Storage answered ${response.status}.`)
    }
}

async function ask(call) {
    const answer = await call()
    if (!answer?.ok) {
        // No answer at all means that the server does not know the field any more.
        throw new UploadError(answer?.reason ?? 'refused', answer?.message)
    }
    return answer
}

const WAITS = [1000, 2000, 4000, 8000]

/** Asks again when the answer was lost, or when Lakeview is not ready yet. */
async function askUntilDone(call, signal) {
    for (let tries = 0; ; tries++) {
        try {
            return await ask(call)
        } catch (error) {
            signal?.throwIfAborted()
            const isFinal = error instanceof UploadError && error.reason !== 'not_yet'
            if (isFinal || tries === WAITS.length) throw error
        }
        await new Promise((resolve) => setTimeout(resolve, WAITS[tries]))
        signal?.throwIfAborted()
    }
}
