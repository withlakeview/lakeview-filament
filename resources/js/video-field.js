import { upload } from './upload.js'

/** The Alpine component of the field: it connects the page and Livewire to the upload. */
export default function lakeviewVideo({ state, playerUrl }) {
    return {
        // The ID of the Attached Video. The server sets it when the upload ends.
        state,
        // `idle`, `uploading`, `preparing` or `failed`.
        phase: 'idle',
        error: '',
        isPlaying: false,
        uploading: null,

        destroy() {
            this.uploading?.abort()
        },

        get posterUrl() {
            return `${playerUrl}/embed/${this.state}/poster`
        },

        get embedUrl() {
            return `${playerUrl}/embed/${this.state}`
        },

        async send(file) {
            if (!file || this.phase === 'uploading') return

            this.phase = 'uploading'
            this.error = ''
            this.uploading = new AbortController()

            try {
                await upload(file, { server: this.server(), signal: this.uploading.signal })
                this.phase = 'preparing'
            } catch (error) {
                if (this.uploading.signal.aborted) return
                console.error(error)
                this.phase = 'failed'
                this.error =
                    error.reason && error.reason !== 'storage'
                        ? error.message
                        : "The upload didn't finish. Try it again."
            }
        },

        server() {
            const call = (method) => (argument) => this.$callSchemaComponentMethod(method, argument)

            return { start: call('startUpload'), finish: call('finishUpload') }
        },
    }
}
