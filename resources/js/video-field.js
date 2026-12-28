import { Upload } from './upload.js'

/** The Alpine component of the field: it connects the page and Livewire to the upload. */
export default function lakeviewVideo({ state, playerUrl, uploadMarkPath }) {
    // Not in the component: Alpine must not wrap these.
    let upload = null
    let form = null

    return {
        // The ID of the Attached Video. The server sets it when the upload ends.
        state,
        // The step of the upload in this page: null, `uploading`, `stopped`, `refused`,
        // `unavailable` or `preparing`.
        step: null,
        file: { name: '', size: 0 },
        sent: 0,
        isFinishing: false,
        // What went wrong: `title` and `line` for the editor, `cause` for the developer.
        problem: {},
        isPlaying: false,
        isDraggedOver: false,

        init() {
            form = this.$el.closest('form')
            // A cloned item of a Repeater brings the mark of the item that it came from.
            if (this.$wire.$get(uploadMarkPath)) this.markUpload(false)
        },

        destroy() {
            upload?.stop()
            this.unlockSave()
        },

        /** What the row shows. Each state has its texts in `texts` and its buttons in the view. */
        get row() {
            if (this.step && this.step !== 'preparing') return this.step
            if (!this.state) return 'empty'
            return this.step ?? 'attached'
        },

        get texts() {
            return {
                empty: {
                    title: 'No video yet',
                    line: 'Drop a file on this row, or use a button.',
                },
                uploading: { title: this.file.name },
                stopped: this.problem,
                refused: this.problem,
                unavailable: this.problem,
                preparing: {
                    title: this.file.name,
                    line: 'Lakeview is preparing your video. You can save now.',
                },
                attached: { title: 'Video' },
            }[this.row]
        },

        get isProblem() {
            return ['stopped', 'refused', 'unavailable'].includes(this.row)
        },

        /** A stopped upload, or one that never started, must give the row back to the old Video. */
        get canCancel() {
            if (['uploading', 'stopped'].includes(this.row)) return true
            return this.isProblem && Boolean(this.state)
        },

        get percent() {
            return this.file.size ? Math.floor((this.sent / this.file.size) * 100) : 0
        },

        get progress() {
            return `Uploading, ${this.percent}% of ${formatSize(this.file.size)}`
        },

        get posterUrl() {
            return `${playerUrl}/embed/${this.state}/poster`
        },

        get embedUrl() {
            return `${playerUrl}/embed/${this.state}`
        },

        async send(file) {
            this.isDraggedOver = false
            if (!file || this.step === 'uploading') return

            this.cancel()
            this.file = { name: file.name, size: file.size }
            this.sent = 0
            upload = new Upload(file, {
                server: this.server(),
                onProgress: (sent) => (this.sent = sent),
                onFinishing: () => (this.isFinishing = true),
            })
            await this.run()
        },

        /** Starts the upload, or continues it after it stopped. */
        async run() {
            const current = upload
            this.step = 'uploading'
            this.problem = {}
            this.isFinishing = false
            this.isPlaying = false
            this.lockSave()

            try {
                await current.run()
                if (current !== upload) return
                upload = null
                this.step = 'preparing'
            } catch (error) {
                if (current !== upload) return
                console.error(error)
                this.step = stepAfter(error, upload)
                this.problem = problemOf(error, this.file)
            }
            this.unlockSave()
        },

        cancel() {
            const current = upload
            upload = null
            this.step = null
            this.unlockSave()
            // Lakeview removes an upload that it could not cancel after 24 hours.
            current?.cancel().catch((error) => console.error(error))
        },

        isLocked: false,

        lockSave() {
            if (this.isLocked) return
            this.isLocked = true
            this.markUpload(true)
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

function stepAfter(error, upload) {
    if (error.reason === 'not_accepted') return 'refused'
    // With an open upload, a new try can work after the developer repairs the setup.
    return error.reason === 'unavailable' && !upload.reference ? 'unavailable' : 'stopped'
}

function problemOf(error, file) {
    switch (error.reason) {
        case 'not_accepted':
            return { title: error.message, line: 'Choose another file.' }
        case 'unavailable':
            return {
                title: error.message,
                line: 'You can still edit and save the rest of the form.',
                cause: error.cause,
            }
        default:
            return { title: "The upload didn't finish. Try it again.", line: file.name }
    }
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
