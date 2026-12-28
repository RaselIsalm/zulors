import { buildVideoPresentationMetadata, readVideoFileMetadata } from '../video-metadata.js';
import { captureVideoPoster } from '../video-poster.js';
import { durationSecondsToObject } from '../../../helpers/media/audio/index.js';

const videoMimeByExtension = {
    mp4: 'video/mp4', m4v: 'video/x-m4v', mov: 'video/quicktime',
    webm: 'video/webm', '3gp': 'video/3gpp', '3g2': 'video/3gpp2',
    mkv: 'video/x-matroska', avi: 'video/x-msvideo', mpg: 'video/mpeg', mpeg: 'video/mpeg',
};
const mimeByExtension = {
    ...videoMimeByExtension,
    jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp',
    mp3: 'audio/mpeg', wav: 'audio/wav', m4a: 'audio/mp4', aac: 'audio/aac', ogg: 'audio/ogg',
    pdf: 'application/pdf', doc: 'application/msword',
    docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ppt: 'application/vnd.ms-powerpoint',
    pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    xls: 'application/vnd.ms-excel',
    xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    txt: 'text/plain', zip: 'application/zip', rar: 'application/vnd.rar',
};
const audioMimes = new Set(['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/mp3', 'audio/ogg', 'audio/webm', 'audio/wav', 'audio/x-m4a', 'audio/x-wav']);
const documentMimes = new Set([
    'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'text/plain', 'application/zip', 'application/x-zip-compressed', 'application/x-rar-compressed', 'application/vnd.rar',
]);

export function publicationMediaMime(file) {
    const mime = String(file?.mime || file?.type || '').toLowerCase().split(';')[0].trim();
    const extension = String(file?.name || '').split('.').pop()?.toLowerCase();
    const containerMime = videoMimeByExtension[extension];

    // Some camera/provider pickers expose a codec MIME or generic binary MIME
    // instead of the container MIME. Prefer a recognized filename container.
    if (containerMime && (!mime || mime === 'application/octet-stream' || ['video/hevc', 'video/h265', 'video/h264', 'video/avc'].includes(mime))) {
        return containerMime;
    }

    if ((!mime || mime === 'application/octet-stream') && mimeByExtension[extension]) return mimeByExtension[extension];

    return mime;
}

export function publicationMediaType(file) {
    const mime = publicationMediaMime(file);

    if (['video/mp4', 'video/quicktime', 'video/webm', 'video/avi', 'video/x-msvideo', 'video/mpeg', 'video/x-m4v', 'video/3gpp', 'video/3gpp2', 'video/x-matroska'].includes(mime)) return 'video';
    if (['image/jpeg', 'image/png', 'image/webp'].includes(mime)) return 'image';
    if (audioMimes.has(mime)) return 'audio';
    if (documentMimes.has(mime)) return 'document';

    return null;
}

export function isPublicationMedia(file) { return Boolean(publicationMediaType(file)) && !/\.gif$/i.test(file?.name || ''); }

const categoryError = (expectedType) => ({
    image: 'Only JPEG, PNG, or WebP photos can be selected here.',
    video: 'Only supported videos can be selected here.',
    document: 'Choose a supported document or archive.',
    audio: 'Only a recorded audio file can be selected here.',
}[expectedType] || 'Choose a supported media file.');

export function assertPublicationMediaType(file, expectedType = null) {
    const actualType = publicationMediaType(file);

    if(! actualType || /\.gif$/i.test(file?.name || '')) {
        throw new Error(categoryError(expectedType));
    }

    if(expectedType && actualType !== expectedType) {
        throw new Error(categoryError(expectedType));
    }

    if(expectedType && file?.name) {
        const extension = file.name.toLowerCase().split('.').pop();
        const namedType = publicationMediaType({ name: file.name });
        const mime = publicationMediaMime(file);
        const allowedAlias = (extension === 'avi' && mime === 'video/avi')
            || (extension === 'zip' && mime === 'application/x-zip-compressed')
            || (extension === 'rar' && mime === 'application/x-rar-compressed')
            || (extension === 'wav' && mime === 'audio/x-wav')
            || (extension === 'm4a' && mime === 'audio/x-m4a')
            || (expectedType === 'audio' && ['webm', 'mp4'].includes(extension));
        if(!allowedAlias && (namedType !== expectedType || mimeByExtension[extension] !== mime)) {
            throw new Error(categoryError(expectedType));
        }
    }
    if(expectedType && (!Number.isFinite(file?.size) || file.size <= 0)) {
        throw new Error('Choose a non-empty attachment.');
    }

    return actualType;
}

const imagePresentationMetadata = async (file, previewUrl = '', makeThumbnail = false) => {
    let width = Math.max(0, Math.round(Number(file?.width || 0)));
    let height = Math.max(0, Math.round(Number(file?.height || 0)));
    let thumbnail = '';

    if((!width || !height || makeThumbnail) && previewUrl && typeof Image === 'function') {
        await new Promise((resolve) => {
            const image = new Image();
            image.onload = () => {
                width = Math.max(0, Math.round(Number(image.naturalWidth || image.width || 0)));
                height = Math.max(0, Math.round(Number(image.naturalHeight || image.height || 0)));
                if (makeThumbnail && width && height && Math.max(width, height) > 480) {
                    try {
                        const canvas = document.createElement('canvas');
                        const scale = 480 / Math.max(width, height);
                        canvas.width = Math.max(1, Math.round(width * scale));
                        canvas.height = Math.max(1, Math.round(height * scale));
                        const context = canvas.getContext('2d');
                        context.fillStyle = '#fff';
                        context.fillRect(0, 0, canvas.width, canvas.height);
                        context.drawImage(image, 0, 0, canvas.width, canvas.height);
                        const jpeg = canvas.toDataURL('image/jpeg', 0.7);
                        if (jpeg.length < 96000) thumbnail = jpeg;
                    } catch { /* The original remains available to the viewer. */ }
                }
                resolve();
            };
            image.onerror = resolve;
            image.src = previewUrl;
        });
    }

    if(! width || ! height) return {};

    return {
        dimensions: { width, height },
        aspect_ratio: width / height,
        is_portrait: width < height,
        orientation: width === height ? 'square' : (width < height ? 'portrait' : 'landscape'),
        ...(thumbnail ? { thumbnail_data_url: thumbnail } : {}),
    };
};

// Android document providers can return a File whose backing permission expires
// while the editor remains open. Copy the bytes while the picker grant is live
// so IndexedDB retries and later uploads never depend on that stale handle.
export async function materializePublicationFile(file, mime = '') {
    if (!file || file.native_file_id || !(file instanceof Blob)) return file;

    try {
        const bytes = await file.arrayBuffer();
        const name = file.name || 'media.bin';
        const type = mime || file.type || 'application/octet-stream';

        if (typeof File === 'function') {
            return new File([bytes], name, {
                type,
                lastModified: Number(file.lastModified) || Date.now(),
            });
        }

        return new Blob([bytes], { type });
    }
    catch (error) {
        throw new Error('The selected file could not be read. Keep the picker permission active and select it again.');
    }
}

// The story editor needs a real File for its creative draft and existing
// direct upload flow. Read the native picker copy instead of a provider URI
// whose WebView permission may expire after the picker closes.
export async function materializeNativePreviewFile(selection, origin = globalThis.location?.origin) {
    const url = new URL(selection.preview_url);
    if (!selection.native_file_id || url.origin !== origin || url.pathname !== `/__zulors_native_media__/${selection.native_file_id}` || url.search || url.hash) {
        throw new Error('Unable to open the selected media. Select it again.');
    }

    const response = await fetch(url.href, { cache: 'no-store', redirect: 'error' });
    const mime = publicationMediaMime(selection);
    if (!response.ok || response.headers.get('content-type')?.split(';')[0] !== mime) {
        throw new Error('Unable to read the selected media. Select it again.');
    }

    const bytes = await response.blob();
    if (bytes.size !== Number(selection.size) || !bytes.size) {
        throw new Error('The selected media is incomplete. Select it again.');
    }

    const file = new File([bytes], selection.name || 'story-media', { type: mime });
    if (selection.duration_seconds) file.duration_seconds = selection.duration_seconds;
    return file;
}

export async function selectPublicationMedia(file, account = null, options = {}) {
    const expectedType = options?.expectedType || null;
    if (/image\/(gif|hei[cf])/.test(publicationMediaMime(file))) throw new Error('GIF and HEIC/HEIF are not supported yet. Choose JPEG, PNG or WebP.');
    const type = assertPublicationMediaType(file, expectedType);
    const mime = publicationMediaMime(file);
    const native = Boolean(file.native_file_id);
    const stableFile = native || options.chatMedia ? file : await materializePublicationFile(file, mime);
    if (options.chatMedia && !native) {
        try { await file.slice(0, 32).arrayBuffer(); }
        catch { throw new Error('The selected file cannot be read. Select it again.'); }
    }
    const canPreview = type !== 'document';
    const url = canPreview ? (native ? file.preview_url || '' : URL.createObjectURL(stableFile)) : '';
    const metadata = {};
    const client_uid = crypto.randomUUID();
    const seconds = Math.max(0, Math.ceil(file.duration_seconds || 0));
    let presentationMetadata = type === 'video'
        ? buildVideoPresentationMetadata(file.width, file.height, file.duration_seconds)
        : (type === 'image' ? await imagePresentationMetadata(file, url, options.chatMedia) : {});
    if (type === 'video' && options.chatMedia && !native && !presentationMetadata.dimensions && typeof document !== 'undefined') {
        presentationMetadata = await readVideoFileMetadata(stableFile);
    }
    const { thumbnail_data_url, ...displayMetadata } = presentationMetadata;
    const item = {
        id: client_uid, client_uid, type, mime, size: file.size, account,
        name: file.name || ({ video: 'video.mp4', image: 'image.jpg', audio: 'audio.webm', document: 'document.pdf' }[type] || 'media.bin'),
        ...(native ? { native_file_id: file.native_file_id } : { file: stableFile }),
        duration_seconds: presentationMetadata.duration_seconds || file.duration_seconds || null,
        width: presentationMetadata.dimensions?.width, height: presentationMetadata.dimensions?.height,
        source_url: url, preview_url: url, thumbnail_url: thumbnail_data_url || '', is_local_preview: true,
        ...(thumbnail_data_url ? { thumbnail_data_url } : {}),
        metadata: {
            ...metadata,
            ...displayMetadata,
            duration: (presentationMetadata.duration_seconds || seconds)
                ? durationSecondsToObject(presentationMetadata.duration_seconds || seconds)
                : null,
        },
        deleted: false,
    };
    if (type === 'video' && (!native || file.preview_url)) {
        item.capture_poster = () => {
            if (!item.poster_promise) {
                item.poster_promise = captureVideoPoster(native ? file.preview_url : stableFile).then(poster => {
                    item.thumbnail_data_url = poster;
                    item.thumbnail_url = poster;
                    return poster;
                });
            }
            return item.poster_promise;
        };
    }

    return item;
}

export function releasePublicationSelection(item) {
    if (item?.preview_url?.startsWith('blob:')) URL.revokeObjectURL(item.preview_url);
}
