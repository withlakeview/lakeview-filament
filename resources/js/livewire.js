/**
 * The differences between Livewire 4, under Filament 5, and Livewire 3, under Filament 4.
 *
 * `isOurs` tells the calls of one kind from the other calls of the page. It gets an object
 * with the `params` of a call.
 */

const isLivewire3 = () => typeof window.Livewire.interceptMessage !== 'function'

/**
 * Makes a call, and rejects when its request fails. Livewire 3 does not say so to the caller:
 * its own promise then waits without an end.
 */
export function callPage(isOurs, call) {
    if (!isLivewire3()) return call()

    let stopWatching
    return new Promise((resolve, reject) => {
        stopWatching = window.Livewire.hook('commit', ({ commit, fail }) => {
            if (!commit.calls.some(isOurs)) return
            fail(() => reject(new Error('The request to the panel failed.')))
        })
        call().then(resolve, reject)
    }).finally(() => stopWatching())
}

/**
 * For a call that changes nothing and draws nothing. Gives its answer to `onAnswer`, and
 * rejects without one.
 *
 * In Livewire 4 it runs next to the other calls of the page, so that a slow Lakeview does not
 * hold Save. Its answer brings the state of the page as it was when the call started, and that
 * must not replace a newer one: the call then rejects, after `onAnswer`. In Livewire 3 the calls
 * of a page wait for each other, so no answer is late.
 */
export async function readFromPage($wire, isOurs, call, onAnswer = () => {}) {
    const page = $wire.__instance
    let isJoined = false
    const stopWatching = isLivewire3() ? watchLivewire3() : watchLivewire4()

    try {
        const answer = await callPage(isOurs, call)
        if (isLivewire3()) onAnswer(answer)
        return answer
    } finally {
        stopWatching()
        // Livewire put another call into the same request. This call stops the drawing of the
        // page for the whole request, so ask for it now.
        if (isJoined) $wire.$refresh()
    }

    function watchLivewire4() {
        return $wire.$interceptMessage(({ message, cancel, onSend, onSuccess }) => {
            const actions = [...message.actions]
            if (!actions.some(isOurs)) return
            isJoined = !actions.every(isOurs)

            let snapshot
            onSend(() => (snapshot = page.snapshotEncoded))
            onSuccess(({ payload }) => {
                onAnswer(payload.effects.returns?.[actions.findIndex(isOurs)])
                if (!isJoined && page.snapshotEncoded !== snapshot) cancel()
            })
        })
    }

    function watchLivewire3() {
        return window.Livewire.hook('commit.pooling', ({ commits }) => {
            for (const { component, calls, resolvers } of commits) {
                if (component !== page || !calls.some(isOurs)) continue
                // A plain redraw is not in `calls`: it only waits for the end of the request.
                isJoined = resolvers.length > 0 || !calls.every(isOurs)
            }
        })
    }
}

/** Calls a method of a table column. In Livewire 4 the call runs next to the other calls of the page. */
export function callTableColumn(page, params) {
    return isLivewire3()
        ? page.$wire.callTableColumnMethod(...params)
        : window.Livewire.fireAction(page, 'callTableColumnMethod', params, { async: true })
}
