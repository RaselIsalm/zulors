export async function requestSessionLogout(sendLogout, timeoutMs = 5000) {
    const controller = new AbortController();
    let timer;
    const deadline = new Promise((_, reject) => {
        timer = setTimeout(() => {
            reject(new Error('The sign-out request timed out.'));
            controller.abort();
        }, timeoutMs);
    });

    try {
        const response = await Promise.race([sendLogout(controller.signal), deadline]);
        if(response?.data?.status !== 'success') {
            throw new Error('The server did not confirm sign-out.');
        }
    }
    catch(error) {
        if(error?.response?.status !== 401) throw error;
    }
    finally {
        clearTimeout(timer);
    }
}
