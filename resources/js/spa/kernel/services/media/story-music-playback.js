import { colibriAPI } from '@/kernel/services/api-client/native/index.js';

function frameStoryMusic(frameData) {
	return frameData?.story_music || frameData?.meta?.story_music?.selected_track || null;
}

function frameHasStoryMusic(frameData) {
	return Boolean(frameStoryMusic(frameData)?.track_id);
}

function createStoryMusicPlayback(playerState) {
	const audio = new Audio();
	audio.loop = true;
	audio.preload = 'auto';

	let requestToken = 0;

	const resetAudio = () => {
		audio.pause();

		try {
			audio.currentTime = 0;
		}
		catch (error) {}
	};

	const setPlaybackError = (value) => {
		playerState.musicPlaybackError = Boolean(value);
	};

	audio.addEventListener('error', () => {
		if(audio.src) setPlaybackError(true);
	});

	const attemptPlayback = () => {
		if(! audio.src || playerState.isPaused) {
			return;
		}

		const token = requestToken;
		const playPromise = audio.play();

		if(playPromise?.catch) {
			playPromise.then(() => {
				if(token === requestToken) setPlaybackError(false);
			}).catch((error) => {
				if(token === requestToken && error?.name !== 'AbortError') setPlaybackError(true);
			});
		}
	};

	const syncMuteState = () => {
		audio.muted = Boolean(playerState.isMuted);
		if(! playerState.isMuted) attemptPlayback();
	};

	const play = () => {
		audio.muted = Boolean(playerState.isMuted);
		attemptPlayback();
	};

	const pause = () => {
		audio.pause();
	};

	const syncPauseState = () => {
		if(playerState.isPaused) {
			pause();
		}
		else {
			play();
		}
	};

	const syncFrame = async () => {
		const frameData = playerState.frameData;
		const musicData = frameStoryMusic(frameData);
		const token = ++requestToken;

		resetAudio();
		audio.removeAttribute('src');
		setPlaybackError(false);
		syncMuteState();

		if(! musicData?.track_id) return;

		if(musicData.baked_into_media) return;

		try {
			const response = await colibriAPI().storyMusic().getFrom(`tracks/${musicData.track_id}/play-url`);

			if(token !== requestToken || playerState.frameData?.id !== frameData?.id) {
				return;
			}

			const playUrl = response?.data?.data?.play_url;
			if(! playUrl) throw new Error('Story music URL is unavailable.');

			audio.src = playUrl;
			audio.load();
			audio.currentTime = 0;
			play();
		}
		catch (error) {
			if(token === requestToken && playerState.frameData?.id === frameData?.id) setPlaybackError(true);
		}
	};

	const destroy = () => {
		requestToken += 1;
		resetAudio();
		audio.removeAttribute('src');
		setPlaybackError(false);
	};

	const retry = () => {
		if(audio.src && ! audio.error && ! playerState.isPaused) {
			setPlaybackError(false);
			audio.muted = Boolean(playerState.isMuted);
			play();
			return;
		}

		syncFrame();
	};

	return {
		syncFrame,
		syncPauseState,
		syncMuteState,
		retry,
		destroy
	};
}

export { createStoryMusicPlayback, frameHasStoryMusic, frameStoryMusic };
