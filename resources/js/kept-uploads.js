/**
 * The browser keeps the reference of an upload until the upload is complete, so that a person
 * can resume it after the tab was closed. The reference is sealed: it shows nothing of the file.
 *
 * Storage can be full, or blocked by the browser. The upload then works, but cannot be resumed later.
 */
export function keepUpload(key, reference) {
    withStorage(key, (storage) => storage.setItem(key, reference))
}

export function keptUpload(key) {
    return withStorage(key, (storage) => storage.getItem(key))
}

export function forgetUpload(key) {
    withStorage(key, (storage) => storage.removeItem(key))
}

/** Without a key, the field cannot be found again after a reload. */
function withStorage(key, work) {
    if (!key) return null
    try {
        return work(window.localStorage)
    } catch (error) {
        console.warn('The browser cannot keep this upload.', error)
        return null
    }
}
