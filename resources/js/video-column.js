import { readFromPage } from './livewire.js'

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

async function check(page, column, recordKey, cells) {
    const params = [column, recordKey, 'checkVideos']
    const isThisCheck = (action) => params.every((param, index) => action.params[index] === param)
    const call = () =>
        window.Livewire.fireAction
            ? window.Livewire.fireAction(page, 'callTableColumnMethod', params, { async: true })
            : page.$wire.callTableColumnMethod(...params)

    // The new content is correct for its Video, also after the table changed.
    const showContent = (checked) => {
        for (const { id, html } of checked ?? []) {
            for (const { videoId, element } of cells) {
                if (videoId === id) element.innerHTML = html
            }
        }
    }

    try {
        await readFromPage(page.$wire, isThisCheck, call, showContent)
    } catch {
        // The cells keep the last known status.
    }
}
