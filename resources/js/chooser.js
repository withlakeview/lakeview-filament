/**
 * The window with the Videos of Lakeview. Alpine must wrap this object before its methods run.
 *
 * - `list({ search, page })` resolves to the answer of the server, or to null without one.
 * - `attach(videoId)` does the same, but rejects without an answer.
 * - `onChosen(video)` runs after the Video was attached.
 */
export function createChooser({ list, attach, onChosen }) {
    let latestList = null

    return {
        search: '',
        videos: [],
        page: 1,
        hasMore: false,
        isLoading: false,
        isChoosing: false,
        // `text` for the editor, `cause` for the developer.
        problem: null,

        reset() {
            Object.assign(this, { search: '', videos: [], hasMore: false, isChoosing: false })
            this.load(1)
        },

        /** Page 1 replaces the list, and a later page goes under it. */
        async load(page) {
            const current = (latestList = {})
            Object.assign(this, { page, isLoading: true, problem: null })

            const answer = await list({ search: this.search, page })
            // The person searched for another text.
            if (current !== latestList) return

            const shown = page === 1 ? [] : this.videos
            const isNew = ({ id }) => !shown.some((video) => video.id === id)
            Object.assign(this, {
                isLoading: false,
                videos: [...shown, ...(answer?.videos ?? []).filter(isNew)],
                hasMore: answer?.hasMore ?? false,
                problem: answer?.ok ? null : { ...problemOf(answer), canTryAgain: true },
            })
        },

        get emptyText() {
            if (this.videos.length || this.isLoading || this.problem) return ''
            return this.search.trim()
                ? 'No video has this in its title.'
                : 'No video in Lakeview is ready yet.'
        },

        async choose({ id }) {
            Object.assign(this, { isChoosing: true, problem: null })
            let answer = null
            try {
                answer = await attach(id)
            } catch (error) {
                console.error(error)
            }
            this.isChoosing = false

            if (answer?.ok) onChosen(answer.video)
            else this.problem = problemOf(answer)
        },
    }
}

function problemOf(answer) {
    return {
        text: answer?.message ?? "Lakeview didn't answer. Try again in a moment.",
        cause: answer?.cause,
    }
}
