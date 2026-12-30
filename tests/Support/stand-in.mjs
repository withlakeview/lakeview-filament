/**
 * A small stand-in for Lakeview and its storage, for the browser tests. It runs in its own
 * process on its own port, so the browser treats it as another site, as it does with the
 * real storage.
 *
 * `POST /_stand-in` starts again with new settings. `GET /_stand-in` tells what arrived.
 */
import { randomUUID } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { createServer } from 'node:http'

const documents = JSON.parse(readFileSync(new URL('./documents.json', import.meta.url), 'utf8'))

const defaults = {
    partSize: 4,
    // Storage answers the browser of another site.
    allowsSites: true,
    // Lakeview makes the Video, but no answer to finalize arrives.
    losesFinalizeAnswer: false,
    // Storage answers 403 to the addresses that came with the start of an upload.
    refusesFirstAddresses: false,
    // Lakeview refuses to start an upload: { "status": 402, "code": "storage_quota_exceeded" }.
    refusesUploads: null,
    // What storage does with a part, by its number:
    // { "2": { "drop": true, "delay": 500, "status": 503, "times": 1 } }. Without `times`, always.
    parts: {},
    // Videos that are in Lakeview from the start, by ID, and the ones that an upload makes.
    // Each one is a list: a check gets the next attributes of it, and then always the last.
    // { "vid-1": [{ "status": "processing" }, { "status": "ready", "duration": 238 }] }.
    videos: {},
    newVideo: [{ status: 'processing' }],
    // Lakeview refuses to tell the status of a Video: { "status": 401, "code": "unauthenticated" }.
    refusesChecks: null,
    // Lakeview refuses the list of Videos, in the same way.
    refusesLists: null,
    videosPerPage: 25,
    // How long Lakeview takes to tell the status of a Video, in milliseconds.
    checkDelay: 0,
}

let settings, sessions, videos, calls, parts

function restart(changes = {}) {
    settings = structuredClone({ ...defaults, ...changes })
    sessions = new Map()
    videos = new Map(
        Object.entries(settings.videos).map(([id, answers]) => [
            id,
            { id, title: 'Tying a bowline', answers },
        ]),
    )
    // Each call to Lakeview: `POST /uploads`.
    calls = []
    // Each part that reached storage, also those that it refused.
    parts = []
}
restart()

function sessionDocument(session, withParts = false) {
    const document = structuredClone(documents.session)
    document.data.id = session.id
    Object.assign(document.data.attributes, {
        file_name: session.fileName,
        file_size: session.fileSize,
        content_type: session.contentType,
        part_size: session.partSize,
        total_parts: session.totalParts,
        status: session.status,
        video_id: session.videoId,
    })
    if (withParts) {
        session.addressesGiven++
        const numbers = Array.from({ length: session.totalParts }, (_, index) => index + 1)
        Object.assign(document.data.attributes, {
            presigned_urls: numbers
                .filter((number) => !session.stored.has(number))
                .map((number) => ({
                    part_number: number,
                    // As long as a real signed address.
                    url: `${origin}/storage/${session.id}/${number}?given=${session.addressesGiven}&X-Amz-Signature=${'0'.repeat(400)}`,
                })),
            completed_parts: numbers
                .filter((number) => session.stored.has(number))
                .map((number) => ({ part_number: number, etag: session.stored.get(number) })),
        })
    }
    return document
}

function videoDocument(video, attributes = nextAnswer(video)) {
    const document = structuredClone(documents.video)
    document.data.id = video.id
    Object.assign(document.data.attributes, { title: video.title }, attributes)
    if (document.data.attributes.status === 'ready') {
        document.data.attributes.thumbnail_url = `${origin}/embed/${video.id}/poster?g=1`
    }
    return document
}

function nextAnswer({ answers }) {
    return answers.length > 1 ? answers.shift() : answers[0]
}

const refusal = (status, code, detail = code) => [
    status,
    {
        errors: [
            {
                status: String(status),
                code,
                title: code,
                detail,
                meta: { retryable: status >= 500 },
            },
        ],
    },
]

const lakeview = {
    'POST /uploads'({ body }) {
        if (settings.refusesUploads) {
            const { status, code, detail } = settings.refusesUploads
            return refusal(status, code, detail)
        }
        const session = {
            id: randomUUID(),
            fileName: body.file_name,
            fileSize: body.file_size,
            contentType: body.content_type,
            partSize: settings.partSize,
            totalParts: Math.ceil(body.file_size / settings.partSize),
            status: 'uploading',
            videoId: null,
            stored: new Map(),
            addressesGiven: 0,
        }
        sessions.set(session.id, session)
        return [201, sessionDocument(session, true)]
    },

    'GET /uploads/:id'({ session }) {
        return [200, sessionDocument(session)]
    },

    'POST /uploads/:id/resume'({ session }) {
        if (session.status !== 'uploading') return refusal(409, 'conflict')
        return [200, sessionDocument(session, true)]
    },

    'POST /uploads/:id/finalize'({ session, body }) {
        if (settings.losesFinalizeAnswer && session.status === 'completed') return null
        if (session.status !== 'uploading') return refusal(409, 'conflict')

        const allStored =
            body.parts.length === session.totalParts &&
            body.parts.every((part) => session.stored.get(part.part_number) === part.etag)
        if (!allStored) return refusal(422, 'validation_failed')

        const title = session.fileName.replace(/\.[^.]+$/, '')
        const video = { id: randomUUID(), title, answers: [...settings.newVideo] }
        videos.set(video.id, video)
        session.status = 'completed'
        session.videoId = video.id

        return settings.losesFinalizeAnswer
            ? null
            : [201, videoDocument({ ...video, answers: [{ status: 'processing' }] })]
    },

    'POST /uploads/:id/cancel'({ session }) {
        if (session.status !== 'uploading') return refusal(409, 'conflict')
        session.status = 'cancelled'
        return [200, sessionDocument(session)]
    },

    // The settings name the newest Video first.
    'GET /videos'({ query }) {
        if (settings.refusesLists) {
            const { status, code } = settings.refusesLists
            return refusal(status, code)
        }
        const search = (query.get('filter[search]') ?? '').toLowerCase()
        const page = Number(query.get('page') ?? 1)
        const found = [...videos.values()]
            .map((video) => videoDocument(video, video.answers[0]).data)
            .filter(({ attributes }) => attributes.status === query.get('filter[status]'))
            .filter(({ attributes }) => attributes.title.toLowerCase().includes(search))
        const size = settings.videosPerPage
        const lastPage = Math.max(1, Math.ceil(found.length / size))
        return [
            200,
            {
                data: found.slice((page - 1) * size, page * size),
                meta: { last_page: lastPage, total: found.length },
            },
        ]
    },

    'PUT /videos/:id'({ video, body }) {
        for (const answer of video.answers) Object.assign(answer, body)
        return [200, videoDocument(video, video.answers[0])]
    },

    'GET /videos/:id'({ video }) {
        if (settings.refusesChecks) {
            const { status, code } = settings.refusesChecks
            return refusal(status, code)
        }
        if (!video) return refusal(404, 'resource_not_found')
        return [200, videoDocument(video)]
    },
}

async function answerLakeview(request, response, path, query, body) {
    const [, resource, id, action] = path.split('/')
    const route = [`/${resource}`, id && ':id', action].filter(Boolean).join('/')
    calls.push(`${request.method} ${route}`)

    if (route === '/videos/:id' && settings.checkDelay) {
        await new Promise((resolve) => setTimeout(resolve, settings.checkDelay))
    }

    if (!request.headers.authorization) return send(response, ...refusal(401, 'unauthenticated'))

    const session = resource === 'uploads' ? sessions.get(id) : undefined
    const video = resource === 'videos' ? videos.get(id) : undefined
    const handler = lakeview[`${request.method} ${route}`]
    if (!handler || (resource === 'uploads' && id && !session)) {
        return send(response, ...refusal(404, 'resource_not_found'))
    }

    const answer = handler({ session, video, query, body: body.length ? JSON.parse(body) : {} })
    if (answer === null) return response.destroy()
    send(response, ...answer)
}

async function answerStorage(request, response, path, body) {
    // On a connection that it used before, Chrome sends a dropped request again by itself.
    response.setHeader('Connection', 'close')
    const cors = settings.allowsSites
        ? {
              'Access-Control-Allow-Origin': '*',
              'Access-Control-Allow-Methods': 'PUT',
              'Access-Control-Allow-Headers': '*',
              'Access-Control-Expose-Headers': 'ETag',
          }
        : {}
    if (request.method === 'OPTIONS') {
        return response.writeHead(settings.allowsSites ? 204 : 403, cors).end()
    }
    // A signed address is only for the upload of its part.
    if (request.method !== 'PUT') return response.writeHead(403, cors).end()

    const [, , id, part] = path.split('/')
    const number = Number(part)
    parts.push({ number, size: body.length, authorization: request.headers.authorization ?? null })

    const rule = settings.parts[number]
    if (rule && (rule.times === undefined || rule.times-- > 0)) {
        if (rule.delay) await new Promise((resolve) => setTimeout(resolve, rule.delay))
        if (rule.drop) return response.destroy()
        if (rule.status) return response.writeHead(rule.status, cors).end()
    }

    const session = sessions.get(id)
    if (settings.refusesFirstAddresses && request.url.includes('?given=1&')) {
        return response.writeHead(403, cors).end()
    }
    if (session?.status !== 'uploading') return response.writeHead(404, cors).end()

    const etag = `"${number.toString(16).padStart(32, '0')}"`
    session.stored.set(number, etag)
    response.writeHead(200, { ...cors, ETag: etag }).end()
}

function send(response, status, document) {
    response.writeHead(status, { 'Content-Type': 'application/vnd.api+json' })
    response.end(JSON.stringify(document))
}

const server = createServer(async (request, response) => {
    const chunks = []
    try {
        for await (const chunk of request) chunks.push(chunk)
    } catch {
        // The browser stopped in the middle of a part.
        return
    }
    const body = Buffer.concat(chunks)
    const [path, query] = request.url.split('?')

    if (path === '/_stand-in') {
        if (request.method === 'POST') restart(JSON.parse(body))
        return send(response, 200, { calls, parts, videos: [...videos.keys()] })
    }
    if (path.startsWith('/storage/')) return answerStorage(request, response, path, body)
    if (path.startsWith('/api/v1/')) {
        const route = path.slice('/api/v1'.length)
        return answerLakeview(request, response, route, new URLSearchParams(query), body)
    }
    if (/^\/embed\/[^/]+$/.test(path)) {
        // It names the time it starts at, so that a test can see what reached the player.
        const start = Number.parseInt(new URLSearchParams(query).get('start') ?? '0', 10)
        return response
            .writeHead(200, { 'Content-Type': 'text/html' })
            .end(`<p>The Lakeview player, from second ${start}</p>`)
    }
    if (/^\/embed\/[^/]+\/poster$/.test(path)) {
        return response
            .writeHead(200, { 'Content-Type': 'image/svg+xml' })
            .end(
                '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 9"><path fill="#38bdf8" d="M0 0h16v9H0z"/></svg>',
            )
    }
    response.writeHead(404).end()
})

let origin
server.listen(0, '127.0.0.1', () => {
    origin = `http://127.0.0.1:${server.address().port}`
    console.log(origin)
})

// Stops with the test run that started it, however that run ends.
process.stdin.on('end', () => process.exit()).resume()
