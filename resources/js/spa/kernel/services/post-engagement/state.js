export function acceptPostMutationResponse(post,response){
    const version=response?.data?.meta?.engagement_version;
    if(version===undefined)return true;
    if(Number(version)<Number(post.engagement_version||0))return false;
    post.engagement_version=Number(version);return true;
}

export function applyPostSnapshot(post,change,pending=false){
    if(change.engagement_version!==undefined && (pending || Number(change.engagement_version)<Number(post.engagement_version||0)))return false;
    const {reactions,bookmarked,bookmarks_count,id,hash_id,...counts}=change;
    if(reactions!==undefined)post.relations.reactions=reactions;
    if(bookmarked!==undefined)post.meta.activity.bookmarked=bookmarked;
    if(bookmarks_count!==undefined)post.bookmarks_count=bookmarks_count;
    Object.assign(post,counts);return true;
}

export function preserveNewerEngagement(current,incoming){
    if(!current || Number(incoming?.engagement_version||0)>=Number(current.engagement_version||0))return incoming;
    return {...incoming,engagement_version:current.engagement_version,
        comments_count:current.comments_count,shares_count:current.shares_count,views_count:current.views_count,bookmarks_count:current.bookmarks_count,
        relations:{...incoming.relations,reactions:current.relations.reactions},
        meta:{...incoming.meta,activity:current.meta.activity}};
}
