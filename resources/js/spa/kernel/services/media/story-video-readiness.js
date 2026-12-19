/**
 * Stories only play video after the server has validated and stored the
 * canonical MP4. Upload completion by itself is not a playback guarantee.
 */
export function isStoryVideoPlaybackReady(media = {}) {
	return media.playback_ready === true
		&& media.metadata?.playback_state === 'ready'
		&& media.metadata?.processing_mode === 'optimized_mp4'
		&& Boolean(media.source_url || media.playback_url);
}

export function storyVideoPlaybackUrl(media = {}) {
	if(!isStoryVideoPlaybackReady(media)) return '';

	return String(media.source_url || media.playback_url || '');
}

export function storyVideoHlsUrl(media = {}) {
	if(!isStoryVideoPlaybackReady(media)) return '';
	const playback = media.metadata?.playback || {};

	return playback.hls_state === 'ready' ? String(playback.hls || '') : '';
}
