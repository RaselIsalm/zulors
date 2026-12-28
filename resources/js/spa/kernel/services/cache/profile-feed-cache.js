const PROFILE_POST_PAGE_SIZE = 10;

const profileFeedCacheKey = (platform, username, contentType) => {
    return `colibri.${platform}.profile_posts.first_page.v1.${encodeURIComponent(username)}.${contentType}.${PROFILE_POST_PAGE_SIZE}`;
};

export { PROFILE_POST_PAGE_SIZE, profileFeedCacheKey };
