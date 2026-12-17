import test from 'node:test';
import assert from 'node:assert/strict';
import { createMemoryHistory, createRouter } from 'vue-router';
import { notificationDestination, openNotificationRoute } from '../../resources/js/spa/kernel/services/notification-navigation.js';

const origin = 'https://zulors.example';
const component = {};

const createNotificationRouter = () => createRouter({
    history: createMemoryHistory(),
    routes: [
        { path: '/', component },
        {
            path: '/messenger', component, meta: { auth: true },
            redirect: '/messenger/inbox',
            children: [
                { path: 'inbox', component },
                { path: 'c/:chat', component },
            ],
        },
        { path: '/publication/:post', component: () => Promise.reject(new Error('Chunk failed')) },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

test('notification routing completes after navigation with its query and hash intact', async () => {
    const router = createNotificationRouter();
    await router.push('/');
    const destination = notificationDestination(router, '/messenger/c/42?message_id=9#message', origin);

    assert.equal(await openNotificationRoute(router, destination, () => true, async () => {}), true);
    assert.equal(router.currentRoute.value.fullPath, '/messenger/c/42?message_id=9#message');
    assert.equal(await openNotificationRoute(router, destination, () => true, async () => {}), true);
    const messenger = notificationDestination(router, '/messenger', origin);
    assert.equal(await openNotificationRoute(router, messenger, () => true, async () => {}), true);
    assert.equal(router.currentRoute.value.fullPath, '/messenger/inbox');
});

test('notification routing rejects other origins, catch-all redirects, and failed loads', async () => {
    const router = createNotificationRouter();
    router.onError(() => {});
    await router.push('/');

    assert.equal(notificationDestination(router, 'https://example.com/messenger/c/42', origin), null);
    assert.equal(notificationDestination(router, '/business/wallet', origin), null);
    const privateDestination = notificationDestination(router, '/messenger/c/42', origin);
    assert.equal(await openNotificationRoute(router, privateDestination, () => false, async () => {}), false);
    const unavailable = notificationDestination(router, '/publication/42', origin);
    assert.equal(await openNotificationRoute(router, unavailable, () => true, async () => {}), false);
    assert.equal(router.currentRoute.value.fullPath, '/');
});
