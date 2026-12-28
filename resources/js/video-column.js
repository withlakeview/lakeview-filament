// The cells that wait for their check, for each table on the page.
const waiting = new WeakMap()

/** The Alpine component of a cell in the table whose Video can still change. */
export default function lakeviewVideoColumn({ videoId, column, recordKey }) {
    return {
        init() {
            const page = this.$wire.__instance
            if (!waiting.has(page)) waiting.set(page, new Map())
            const columns = waiting.get(page)

            // The cells of one table start together, and make one call.
            if (!columns.has(column)) {
                columns.set(column, [])
                setTimeout(() => {
                    const cells = columns.get(column)
                    columns.delete(column)
                    check(page, column, recordKey, cells)
                }, 50)
            }
            columns.get(column).push({ videoId, element: this.$el })
        },
    }
}

/**
 * The call runs next to the other calls of the page, so a slow Lakeview does not hold the
 * table. Its answer brings the state of the table as it was when the call started, and that
 * must not replace a newer one.
 */
async function check(page, column, recordKey, cells) {
    const isThisCheck = ({ params }) =>
        params[0] === column && params[1] === recordKey && params[2] === 'checkVideos'

    let isAlone = true
    const stopWatching = page.$wire.$interceptMessage(({ message, cancel, onSend, onSuccess }) => {
        const actions = [...message.actions]
        if (!actions.some(isThisCheck)) return

        isAlone = actions.every(isThisCheck)
        let snapshot
        onSend(() => (snapshot = page.snapshotEncoded))
        onSuccess(({ payload }) => {
            // The new content is correct for its Video, also after the table changed.
            const checked = payload.effects.returns?.[actions.findIndex(isThisCheck)] ?? []
            for (const { id, html } of checked) {
                for (const { videoId, element } of cells) {
                    if (videoId === id) element.innerHTML = html
                }
            }
            if (isAlone && page.snapshotEncoded !== snapshot) cancel()
        })
    })

    try {
        await Livewire.fireAction(
            page,
            'callTableColumnMethod',
            [column, recordKey, 'checkVideos'],
            { async: true },
        )
    } catch {
        // The cells keep the last known status.
    } finally {
        stopWatching()
    }

    // Livewire put another call, such as a change of the page, into the same message. The
    // check stops the drawing of the table for the whole message, so ask for it now.
    if (!isAlone) page.$wire.$refresh()
}
