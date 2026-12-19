document.getElementById('retry')?.addEventListener('click', () => window.location.reload());
window.addEventListener('online', () => window.location.reload(), { once: true });

if (['/', '/home'].includes(window.location.pathname)) {
    try {
        const maxAge = 24 * 60 * 60 * 1000;
        const read = key => {
            const entry = JSON.parse(window.localStorage.getItem(key) || 'null');
            const age = Date.now() - Number(entry?.timestamp || 0);
            return age >= 0 && age <= maxAge ? entry : null;
        };
        const variants = ['mobile', 'desktop'];
        const sessions = variants.map(variant => ({
            variant,
            entry: read(`colibri.${variant}.bootstrap.v1`),
        })).filter(({ entry }) => entry?.data?.auth?.status === true && entry.data.auth.user?.id);
        const viewerIds = new Set(sessions.map(({ entry }) => String(entry.data.auth.user.id)));

        if (viewerIds.size === 1) {
            const { variant, entry } = sessions.sort((a, b) => b.entry.timestamp - a.entry.timestamp)[0];
            const viewer = entry.data.auth.user.id;
            const feed = read(`colibri.${variant}.timeline.public_feed.first_page.v2.${viewer}`);
            const posts = Array.isArray(feed?.data) ? feed.data : [];
            const section = document.createElement('section');
            const title = document.createElement('h2');
            title.textContent = 'Saved Home feed';
            section.append(title);

            for (const post of posts.filter(post => post && post.type !== 'ad' && !post.meta?.is_sensitive
                && !post.meta?.is_optimistic && post.content && /^[a-zA-Z0-9_-]{1,100}$/.test(post.hash_id || '')).slice(0, 4)) {
                const article = document.createElement('article');
                const author = document.createElement('strong');
                const content = document.createElement('p');
                const link = document.createElement('a');
                author.textContent = post.relations?.user?.name || post.relations?.user?.username || '';
                content.textContent = String(post.content).slice(0, 500);
                link.href = '/publication/' + post.hash_id;
                link.textContent = 'Open post';
                article.append(author, content, link);
                section.append(article);
            }

            if (section.children.length > 1) document.querySelector('main')?.append(section);
        }
    }
    catch {}
}
