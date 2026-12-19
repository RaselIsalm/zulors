export function getReactionCount(reaction) {
    return Number(reaction.total || 0) + Number(reaction.test_total || 0);
}

export function getTestReactionCount(reactions) {
    return reactions.reduce((total, reaction) => {
        return total + (reaction.show_test_reaction_label === false ? 0 : Number(reaction.test_total || 0));
    }, 0);
}
