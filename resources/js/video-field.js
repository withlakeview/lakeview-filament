import { forgetUpload, keepUpload, keptUpload } from './kept-uploads.js'
import { Upload } from './upload.js'

const CHECK_EVERY = 5000
const LONGEST_WAIT = 60000

/** The Alpine component of the field: it connects the page and Livewire to the upload. */
export default function lakeviewVideo({
    state,
    video,
    canChange,
    chooserId,
    playerUrl,
    uploadMarkPath,
    uploadKey,
}) {
    // Not in the component: Alpine must not wrap these.
    let upload = null
    // The Unfinished Upload that the row offers: `reference` and `file`.
    let unfinished = null
    // The upload in this page continues an Unfinished Upload.
    let isResumed = false
    let form = null
    let timer = null
    let latestCheck = null
    let latestList = null
    // How many checks in a row got no answer from the panel itself.
    let failures = 0

    return {
        // The ID of the Attached Video. The server sets it when the upload ends.
        state,
        // What is known of the Attached Video: `id`, and after an answer also `status`,
        // `title`, `length`, `posterUrl` and `isFinal`.
        video: { id: null },
        // The step of an upload: null, `uploading`, `stopped`, `refused` or `unavailable`, and for
        // an Unfinished Upload `unfinished`, or `mismatched` after a different file. During it,
        // the Attached Video stays what it was.
        step: null,
        // Lakeview gave no answer to the last check.
        isSilent: false,
        needsCheck: false,
        file: { name: '', size: 0 },
        sent: 0,
        isFinishing: false,
        // What went wrong: `title`, `line` and `advice` for the editor, `cause` for the developer.
        problem: {},
        isPlaying: false,
        isDraggedOver: false,
        // The window with the Videos of Lakeview.
        chooser: emptyChooser(),

        init() {
            form = this.$el.closest('form')
            this.video = video ?? { id: this.state }
            this.onVisible = () => this.needsCheck && this.check()
            document.addEventListener('visibilitychange', this.onVisible)
            // `run` and `choose` follow their own Video.
            this.$watch('state', (id) => {
                if (this.step !== 'uploading' && !this.chooser.isChoosing) this.follow(id)
            })
            if (this.state) this.startChecks()
            // A cloned item of a Repeater brings the mark of the item that it came from.
            if (this.$wire.$get(uploadMarkPath)) this.markUpload(false)
            this.offerUnfinished()
        },

        destroy() {
            upload?.stop()
            this.stopChecks()
            document.removeEventListener('visibilitychange', this.onVisible)
            this.unlockSave()
        },

        /** What the row shows. Each state has its texts in `texts` and its buttons in the view. */
        get row() {
            if (this.step) return this.step
            if (!this.state) return 'empty'
            // The setup can also be found broken by a check.
            if (this.problem.title) return 'unavailable'
            return ROWS[this.video.status] ?? 'unknown'
        },

        get texts() {
            const texts = {
                empty: {
                    title: 'No video yet',
                    advice: 'Drop a file on this row, or use a button.',
                },
                uploading: { title: this.file.name },
                stopped: this.problem,
                refused: this.problem,
                unavailable: this.problem,
                unfinished: {
                    title: 'Unfinished upload',
                    line: `Resume with the same file: ${this.file.name}`,
                },
                mismatched: {
                    title: "This isn't the file that you started with.",
                    line: `Resume with the original file: ${this.file.name}`,
                },
                unknown: {
                    title: this.video.title ?? 'Video',
                    line: this.isSilent
                        ? "Lakeview didn't answer. The status shows here when it does."
                        : '',
                },
                preparing: {
                    title: this.video.title ?? 'Video',
                    line: 'Lakeview is preparing your video. You can save now.',
                },
                ready: { title: this.video.title },
                failed: {
                    title: "Lakeview couldn't prepare this video.",
                    advice: 'Replace it with another file, or remove it.',
                },
                rejected: {
                    title: 'This video is over a limit of your Lakeview plan or of Lakeview itself.',
                    advice: 'Replace it with a different file, or remove it.',
                },
                archived: {
                    title: "This video is archived in Lakeview and can't play.",
                    advice: 'Replace it with another file, or remove it.',
                },
                missing: {
                    title: 'This video is no longer in Lakeview.',
                    advice: chooserId
                        ? 'Choose or upload another one, or remove it.'
                        : 'Upload another one, or remove it.',
                },
            }[this.row]

            // Advice is only for a person who can follow it.
            return { title: texts.title, line: texts.line ?? (canChange ? texts.advice : '') }
        },

        get isProblem() {
            return PROBLEMS.includes(this.row)
        },

        /** A stopped upload, or one that never started, must give the row back to the old Video. */
        get canCancel() {
            if (['uploading', 'stopped'].includes(this.step)) return true
            if (this.isUnfinished) return false
            return Boolean(this.step && this.state)
        },

        get isUnfinished() {
            return ['unfinished', 'mismatched'].includes(this.step)
        },

        get canReplace() {
            return !['empty', 'unavailable'].includes(this.row) && !this.step
        },

        /** A refused file leaves an empty row empty. */
        get canChoose() {
            return this.row === 'empty' || (this.row === 'refused' && !this.state)
        },

        get percent() {
            return this.file.size ? Math.floor((this.sent / this.file.size) * 100) : 0
        },

        get progress() {
            return `Uploading, ${this.percent}% of ${formatSize(this.file.size)}`
        },

        get embedUrl() {
            return `${playerUrl}/embed/${this.video.id}`
        },

        /** Makes this Video the one of the row, with what is known of it. */
        follow(id, known = {}) {
            if (id === this.video.id) return
            this.stopChecks()
            this.isPlaying = false
            this.problem = {}
            this.video = { id, ...known }
            if (id && !known.isFinal) this.startChecks()
        },

        startChecks() {
            this.needsCheck = true
            this.isSilent = false
            failures = 0
            this.check()
        },

        stopChecks() {
            this.needsCheck = false
            latestCheck = null
            clearTimeout(timer)
        },

        /** Asks for the status, and again after a time until it is final. */
        async check() {
            clearTimeout(timer)
            const isCurrent = () => latestCheck === check && !document.hidden
            const check = (latestCheck = {})

            const answer = await inTurn(() => isCurrent() && this.ask('checkVideo'))
            // A visible tab starts a new check.
            if (!isCurrent()) return

            if (answer?.reason === 'unavailable') {
                this.problem = problemOf(answer, this.file)
                return this.stopChecks()
            }
            if (answer?.ok && answer.video.id === this.video.id) {
                this.video = answer.video
                if (answer.video.isFinal) return this.stopChecks()
            }
            if (answer?.reason === 'refused') return this.stopChecks()

            this.isSilent = !answer?.ok
            failures = answer ? 0 : failures + 1
            const wait = CHECK_EVERY * 2 ** Math.max(failures - 1, 0)
            timer = setTimeout(() => this.check(), Math.min(wait, LONGEST_WAIT))
        },

        /**
         * For the methods in `READS`. Null without an answer. The call runs next to the other
         * ones, so that a slow Lakeview does not hold Save. Its answer brings the state of the
         * form as it was when the call started, and that must not replace a newer one.
         */
        async ask(method, options = {}) {
            const page = this.$wire.__instance
            let isJoined = false
            const stopWatching = this.$wire.$interceptMessage(
                ({ message, cancel, onSend, onSuccess }) => {
                    const isRead = ({ params }) => READS.includes(params[1])
                    const actions = [...message.actions]
                    if (!actions.some(isRead)) return
                    isJoined = !actions.every(isRead)
                    if (isJoined) return

                    let snapshot
                    onSend(() => (snapshot = page.snapshotEncoded))
                    onSuccess(() => page.snapshotEncoded !== snapshot && cancel())
                },
            )

            try {
                return await this.$callSchemaComponentMethod(method, options, { async: true })
            } catch {
                return null
            } finally {
                stopWatching()
                // Livewire put another call into the same message. This call stops the drawing of
                // the page for the whole message, so ask for it now.
                if (isJoined) this.$wire.$refresh()
            }
        },

        openChooser() {
            this.chooser = emptyChooser()
            this.$dispatch('open-modal', { id: chooserId })
            this.loadVideos(1)
        },

        /** Page 1 replaces the list, and a later page goes under it. */
        async loadVideos(page) {
            const list = (latestList = {})
            const { search } = this.chooser
            Object.assign(this.chooser, { page, isLoading: true, problem: null })

            const answer = await this.ask('listVideos', { search, page })
            // The person searched for another text.
            if (list !== latestList) return

            const shown = page === 1 ? [] : this.chooser.videos
            const isNew = ({ id }) => !shown.some((video) => video.id === id)
            Object.assign(this.chooser, {
                isLoading: false,
                videos: [...shown, ...(answer?.videos ?? []).filter(isNew)],
                hasMore: answer?.hasMore ?? false,
                problem: answer?.ok ? null : { ...chooserProblemOf(answer), canTryAgain: true },
            })
        },

        get chooserText() {
            const { videos, isLoading, problem, search } = this.chooser
            if (videos.length || isLoading || problem) return ''
            return search.trim()
                ? 'No video has this in its title.'
                : 'No video in Lakeview is ready yet.'
        },

        async choose({ id }) {
            Object.assign(this.chooser, { isChoosing: true, problem: null })
            let answer = null
            try {
                answer = await this.$callSchemaComponentMethod('chooseVideo', { videoId: id })
            } catch (error) {
                console.error(error)
            }
            this.chooser.isChoosing = false

            if (!answer?.ok) {
                this.chooser.problem = chooserProblemOf(answer)
                return
            }
            this.dropUpload()
            this.follow(id, answer.video)
            this.$dispatch('close-modal', { id: chooserId })
        },

        /** The save gave the Video a new title. */
        rename({ id, title }) {
            if (id === this.video.id) this.video.title = title
        },

        async remove() {
            const answer = await this.$callSchemaComponentMethod('removeVideo')
            if (!answer?.ok) console.error('The panel refused to remove the video.', answer)
        },

        /** Shows the upload that an earlier visit to this form did not complete. */
        async offerUnfinished() {
            const reference = keptUpload(uploadKey)
            if (!reference) return

            const answer = await this.ask('findUnfinishedUpload', { reference })
            // The person started something else before the answer came.
            if (keptUpload(uploadKey) !== reference || this.step) return

            if (answer?.ok) {
                unfinished = { reference, file: answer.file }
                this.file = answer.file
                this.step = 'unfinished'
            } else if (answer?.reason === 'ended') {
                forgetUpload(uploadKey)
                this.step = 'refused'
                this.problem = TOO_OLD
            } else {
                return
            }
            this.stopChecks()
            this.isPlaying = false
        },

        /** Starts an upload with this file, or resumes the Unfinished Upload with it. */
        async send(file) {
            this.isDraggedOver = false
            if (!file || this.step === 'uploading') return
            if (unfinished && !isSameFile(file, unfinished.file)) {
                this.step = 'mismatched'
                return
            }

            const reference = unfinished?.reference
            if (!reference) this.dropUpload()
            unfinished = null
            isResumed = Boolean(reference)
            this.file = { name: file.name, size: file.size }
            this.sent = 0
            const current = new Upload(file, {
                server: this.server(),
                reference,
                onStarted: (started) => current === upload && keepUpload(uploadKey, started),
                onProgress: (sent) => (this.sent = sent),
                onFinishing: () => (this.isFinishing = true),
            })
            upload = current
            await this.run()
        },

        /** Starts the upload, or continues it after it stopped. */
        async run() {
            const current = upload
            this.step = 'uploading'
            this.stopChecks()
            this.problem = {}
            this.isFinishing = false
            this.isPlaying = false
            this.lockSave()

            try {
                const { videoId } = await current.run()
                if (current !== upload) return
                upload = null
                forgetUpload(uploadKey)
                this.step = null
                this.follow(videoId, { status: 'processing', title: nameWithoutEnding(this.file) })
            } catch (error) {
                if (current !== upload) return
                console.error(error)
                if (!upload.reference) forgetUpload(uploadKey)
                const isTooOld = isResumed && error.reason === 'ended'
                this.step = isTooOld ? 'refused' : stepAfter(error, upload)
                this.problem = isTooOld ? TOO_OLD : problemOf(error, this.file)
            }
            this.unlockSave()
        },

        /** Ends the upload, and gives the row back to the Attached Video. */
        cancel() {
            this.dropUpload()
            if (this.state !== this.video.id) this.follow(this.state)
            else if (this.state) this.startChecks()
        },

        dropUpload() {
            const cancelling = unfinished
                ? this.server().cancel({ reference: unfinished.reference })
                : upload?.cancel()
            upload = null
            unfinished = null
            forgetUpload(uploadKey)
            this.step = null
            this.problem = {}
            this.unlockSave()
            // Lakeview removes an upload that it could not cancel after 24 hours.
            cancelling?.catch((error) => console.error(error))
        },

        isLocked: false,

        lockSave() {
            if (this.isLocked) return
            this.isLocked = true
            this.markUpload(true)
            window.addEventListener('beforeunload', askToStay)
            form?.dispatchEvent(
                new CustomEvent('form-processing-started', {
                    detail: { message: 'Uploading video...' },
                }),
            )
        },

        // Filament counts these events, so each start must have exactly one finish.
        unlockSave() {
            if (!this.isLocked) return
            this.isLocked = false
            this.markUpload(false)
            window.removeEventListener('beforeunload', askToStay)
            form?.dispatchEvent(new CustomEvent('form-processing-finished'))
        },

        /** Goes to the server with the next request, so that the server can refuse a save. */
        markUpload(isUploading) {
            // Without a parent, the path is a property of the page, and the page does not have it.
            if (uploadMarkPath.includes('.')) this.$wire.$set(uploadMarkPath, isUploading, false)
        },

        server() {
            const call = (method) => (argument) => this.$callSchemaComponentMethod(method, argument)

            return {
                start: call('startUpload'),
                resume: call('resumeUpload'),
                finish: call('finishUpload'),
                cancel: call('cancelUpload'),
                explainRefusedSite: call('explainRefusedSite'),
            }
        },
    }
}

const ROWS = {
    pending: 'preparing',
    uploading: 'preparing',
    processing: 'preparing',
    ready: 'ready',
    failed: 'failed',
    cancelled: 'failed',
    rejected: 'rejected',
    archived: 'archived',
    missing: 'missing',
}

/** The methods of the field that change nothing in the form. */
const READS = ['checkVideo', 'listVideos', 'findUnfinishedUpload']

const emptyChooser = () => ({
    search: '',
    videos: [],
    page: 1,
    hasMore: false,
    isLoading: false,
    isChoosing: false,
    // `text` for the editor, `cause` for the developer.
    problem: null,
})

const PROBLEMS = [
    'stopped',
    'refused',
    'unavailable',
    'mismatched',
    'failed',
    'rejected',
    'archived',
    'missing',
]

const TOO_OLD = { title: 'This upload is too old to resume.', advice: 'Upload the file again.' }

/** The browser then shows its own question before it closes the tab. */
const askToStay = (event) => event.preventDefault()

let lastTurn = Promise.resolve()

/** The checks of all fields on the page run one after the other, so that many fields do not send many calls at once. */
function inTurn(work) {
    const turn = lastTurn.then(work)
    lastTurn = turn.catch(() => {})
    return turn
}

function stepAfter(error, upload) {
    if (error.reason === 'not_accepted') return 'refused'
    // With an open upload, a new try can work after the developer repairs the setup.
    return error.reason === 'unavailable' && !upload.reference ? 'unavailable' : 'stopped'
}

function problemOf(error, file) {
    switch (error.reason) {
        case 'not_accepted':
            return { title: error.message, advice: 'Choose another file.' }
        case 'unavailable':
            return {
                title: error.message,
                advice: 'You can still edit and save the rest of the form.',
                cause: error.cause,
            }
        default:
            return { title: "The upload didn't finish. Try it again.", line: file.name }
    }
}

/** `file` is what the server knows of the Unfinished Upload. */
function isSameFile({ name, size, lastModified }, file) {
    return name === file.name && size === file.size && lastModified === file.lastChanged
}

function chooserProblemOf(answer) {
    return {
        text: answer?.message ?? "Lakeview didn't answer. Try again in a moment.",
        cause: answer?.cause,
    }
}

/** Lakeview gives a new Video this title. */
function nameWithoutEnding(file) {
    return file.name.replace(/\.[^.]+$/, '')
}

function formatSize(bytes) {
    const units = ['B', 'KB', 'MB', 'GB', 'TB']
    let size = bytes
    while (size >= 1000 && units.length > 1) {
        size /= 1000
        units.shift()
    }
    return `${Number(size.toFixed(1))} ${units[0]}`
}
