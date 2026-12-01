const DEFAULT_PARTICIPANT_COLOR = '#6b7280';

const objectOrEmpty = value => value && typeof value === 'object' && !Array.isArray(value) ? value : {};

const normalizeMedia = value => objectOrEmpty(value);

const normalizeParentMessage = value => {
	if(!value || typeof value !== 'object' || Array.isArray(value)) {
		return null;
	}

	const relations = objectOrEmpty(value.relations);
	const user = objectOrEmpty(relations.user || value.user);
	const participant = objectOrEmpty(relations.participant || value.participant);

	return {
		...value,
		user: {
			...user,
			name: user.name || user.username || 'Unknown sender',
		},
		participant: {
			...participant,
			color: participant.color || DEFAULT_PARTICIPANT_COLOR,
		},
		relations: {
			...relations,
			media: normalizeMedia(relations.media || value.media),
			link_snapshot: relations.link_snapshot || value.link_snapshot || null,
		},
	};
};

export const normalizeMessageForDisplay = value => {
	const message = objectOrEmpty(value);
	const relations = objectOrEmpty(message.relations);
	const meta = objectOrEmpty(message.meta);
	const user = objectOrEmpty(relations.user || message.user);
	const participant = objectOrEmpty(relations.participant || message.participant);

	return {
		...message,
		content: message.content ?? '',
		date: objectOrEmpty(message.date),
		meta: {
			...meta,
			is_deleted: Boolean(meta.is_deleted),
			is_translatable: Boolean(meta.is_translatable),
		},
		relations: {
			...relations,
			user: {
				...user,
				name: user.name || user.username || 'Unknown sender',
			},
			participant: {
				...participant,
				color: participant.color || DEFAULT_PARTICIPANT_COLOR,
			},
			reactions: Array.isArray(relations.reactions) ? relations.reactions : [],
			parent: normalizeParentMessage(relations.parent || message.parent),
			media: normalizeMedia(relations.media || message.media),
			link_snapshot: relations.link_snapshot || message.link_snapshot || null,
		},
	};
};

export default normalizeMessageForDisplay;
