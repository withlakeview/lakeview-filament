import { createChooser } from './chooser.js'
import { forgetUpload, keepUpload, keptUpload } from './kept-uploads.js'
import { callPage, readFromPage } from './livewire.js'
import { StatusChecks } from './status-checks.js'
import { Upload } from './upload.js'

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
    let checks = null

    return {
        // The ID of the Attached Video. The server sets it when the upload ends.
        state,
        // What is known of the Attached Video: `id`, and after an answer also `group`,
        // `title`, `length`, `posterUrl` and `isFinal`. See `describe` in `LakeviewVideo.php`.
        video: { id: null },
        // The step of an upload: null, `uploading`, `stopped`, `refused` or `unavailable`, and for
        // an Unfinished Upload `unfinished`, or `mismatched` after a different file. During it,
        // the Attached Video stays what it was.
        step: null,
        // Lakeview gave no answer to the last check.
        isSilent: false,
        file: { name: '', size: 0 },
        sent: 0,
        isFinishing: false,
        // What went wrong: `title`, `line` and `advice` for the editor, `cause` for the developer.
        problem: {},
        isPlaying: false,
        isDraggedOver: false,
        // The window with the Videos of Lakeview: see `init`.
        chooser: {},

        init() {
            form = this.$el.closest('form')
            this.video = video ?? { id: this.state }
            this.chooser = createChooser({
                list: (options) => this.ask('listVideos', options),
                attach: (videoId) => this.change('chooseVideo', { videoId }),
                onChosen: (chosen) => {
                    this.dropUpload()
                    this.follow(chosen.id, chosen)
                    this.$dispatch('close-modal', { id: chooserId })
                },
            })
            checks = new StatusChecks(
                () => this.ask('checkVideo'),
                (answer) => this.takeStatus(answer),
            )
            // `run` and the chooser follow their own Video.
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
            checks.destroy()
            this.unlockSave()
        },

        /** What the row shows. Each state has its texts in `texts` and its buttons in the view. */
        get row() {
            if (this.step) return this.step
            if (!this.state) return 'empty'
            // The setup can also be found broken by a check.
            if (this.problem.title) return 'unavailable'
            return this.video.group ?? 'unknown'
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
            checks.stop()
            this.isPlaying = false
            this.problem = {}
            this.video = { id, ...known }
            if (id && !known.isFinal) this.startChecks()
        },

        startChecks() {
            this.isSilent = false
            checks.start()
        },

        /** Returns true when no other check is necessary. */
        takeStatus(answer) {
            if (answer?.reason === 'unavailable') this.problem = problemOf(answer, this.file)
            if (['unavailable', 'refused'].includes(answer?.reason)) return true

            this.isSilent = !answer?.ok
            if (!answer?.ok || answer.video.id !== this.video.id) return false
            this.video = answer.video
            return answer.video.isFinal
        },

        /** For the methods in `READS`. Null without an answer. */
        async ask(method, options = {}) {
            const isRead = ({ params }) => READS.includes(params[1])
            try {
                return await readFromPage(this.$wire, isRead, () =>
                    this.$callSchemaComponentMethod(method, options, { async: true }),
                )
            } catch {
                return null
            }
        },

        /** For the methods that change something. Rejects without an answer. */
        change(method, options = {}) {
            // The same object, and not only the same method: two fields can send at the same time.
            const isThisCall = ({ params }) => params[2] === options
            return callPage(isThisCall, () => this.$callSchemaComponentMethod(method, options))
        },

        openChooser() {
            this.$dispatch('open-modal', { id: chooserId })
            this.chooser.reset()
        },

        /** The save gave the Video a new title. */
        rename({ id, title }) {
            if (id === this.video.id) this.video.title = title
        },

        async detach() {
            const answer = await this.change('detachVideo')
            if (!answer?.ok) console.error('The panel refused to detach the video.', answer)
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
            checks.stop()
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
            checks.stop()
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
                this.follow(videoId, { group: 'preparing', title: nameWithoutEnding(this.file) })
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

        /** Empties the row. The browser keeps the upload, so that this form offers it at the next visit. */
        leaveUpload() {
            upload?.stop()
            upload = null
            unfinished = null
            this.step = null
            this.problem = {}
            this.unlockSave()
        },

        dropUpload() {
            const cancelling = unfinished
                ? this.server().cancel({ reference: unfinished.reference })
                : upload?.cancel()
            forgetUpload(uploadKey)
            this.leaveUpload()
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
            const call = (method) => (argument) => this.change(method, argument)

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

/** The methods of the field that change nothing in the form. */
const READS = ['checkVideo', 'listVideos', 'findUnfinishedUpload']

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
