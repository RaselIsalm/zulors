import { onMounted, onUnmounted, getCurrentInstance, watch } from 'vue';
import { colibriEventBus } from '@/kernel/events/bus/index.js';
import { colibriAPI } from '@/kernel/services/api-client/native/index.js';
import { applyPostSnapshot } from '@/kernel/services/post-engagement/state.js';
export {acceptPostMutationResponse} from '@/kernel/services/post-engagement/state.js';
import { observeQualifiedView } from '@/kernel/services/post-engagement/qualified-view.js';

const eventName='timeline:post-engagement-updated';
const entries=new Set();
const pending=new Map();
let timer, debounceTimer, channel, realtime, scope='', running=false, generation=0, refreshAll=false;
const dirty=new Set();
const viewer=()=>String(window.__zulorsBoot?.authUserId ?? window.__zulorsBoot?.serverAuthUserId ?? 'session');
const notify=(ids)=>{
    colibriEventBus.emit('timeline:engagement-invalidated',{postIds:ids});
    if(!ids)refreshAll=true;else ids.forEach(id=>dirty.add(id));
    clearTimeout(debounceTimer);debounceTimer=setTimeout(()=>{const batch=refreshAll?undefined:[...dirty];dirty.clear();refreshAll=false;refresh(batch);},250);
};
async function refresh(ids) {
    if(document.hidden)return;
    if(running){if(!ids)refreshAll=true;else ids.forEach(id=>dirty.add(id));return;}
    const requestGeneration=generation;
    const enabled=[...entries].filter(e=>e.post()?.meta?.post_engagement?.sync && e.post()?.id && !pending.has(e.post().id) && e.root() && e.root().getBoundingClientRect().bottom>0 && e.root().getBoundingClientRect().top<window.innerHeight);
    const wanted=[...new Set(enabled.filter(e=>!ids || ids.includes(e.post().id)).map(e=>e.post().id))];
    if(!wanted.length)return;
    running=true;
    try{
        for(let i=0;i<wanted.length;i+=50){
            const response=await colibriAPI().userTimeline().params({ids:wanted.slice(i,i+50)}).getFrom('posts/engagements');
            if(requestGeneration!==generation)return;
            for(const snapshot of response.data.data||[])publishPostEngagement({id:snapshot.id},snapshot);
            for(const id of response.data.unavailable||[])publishPostEngagement({id:Number(id)},{unavailable:true});
        }
    }catch{/* Focus/reconnect/poll retries without blocking post interactions. */}
    finally{running=false;if(dirty.size || refreshAll)notify(refreshAll?undefined:[...dirty]);}
}
function start(){
    if(timer)return;
    scope=viewer();
    if(window.BroadcastChannel){channel=new BroadcastChannel('zulors-post-engagement.'+scope);channel.onmessage=e=>notify(e.data?.postIds);}
    window.addEventListener('focus',focus);window.addEventListener('online',focus);
    document.addEventListener('visibilitychange',focus);window.addEventListener('zulors:post-mutation',mutation);
    window.addEventListener('zulors:account-scope-changed',accountChanged);
    timer=setInterval(()=>{setupRealtime();refresh();},30000);
    setupRealtime();
}
function setupRealtime(){
    if(realtime || !window.ColibriBRD)return;
    realtime=window.ColibriBRD.channel('timeline.public');
    realtime.listen('.timeline.post.updated',realtimeUpdate);
    window.ColibriBRD.connector?.pusher?.connection?.bind?.('connected',focus);
    // Echo's reconnect is supplemented by focus/online and the bounded foreground poll.
}
function realtimeUpdate(event){if(event?.data?.post_id)notify([Number(event.data.post_id)]);}
function focus(){if(!document.hidden)notify();}
function mutation(event){const {postId,pending:active}=event.detail||{};if(!postId)return;
    const n=(pending.get(postId)||0)+(active?1:-1);if(n>0)pending.set(postId,n);else{pending.delete(postId);notify([postId]);channel?.postMessage({postIds:[postId]});}}
function accountChanged(event){generation++;dirty.clear();refreshAll=false;channel?.close();channel=null;pending.clear();scope=String(event?.detail?.viewerId ?? 'guest');if(window.BroadcastChannel){channel=new BroadcastChannel('zulors-post-engagement.'+scope);channel.onmessage=e=>notify(e.data?.postIds);}focus();}
function stop(){
    if(entries.size)return;
    generation++;dirty.clear();refreshAll=false;clearInterval(timer);clearTimeout(debounceTimer);timer=null;channel?.close();channel=null;pending.clear();
    window.ColibriBRD?.connector?.pusher?.connection?.unbind?.('connected',focus);
    realtime?.stopListening('.timeline.post.updated',realtimeUpdate);realtime=null;
    window.removeEventListener('focus',focus);window.removeEventListener('online',focus);document.removeEventListener('visibilitychange',focus);
    window.removeEventListener('zulors:post-mutation',mutation);window.removeEventListener('zulors:account-scope-changed',accountChanged);
}
export function publishPostEngagement(post,change){colibriEventBus.emit(eventName,{postId:post.id,change});}
export function usePostEngagementSync(postData){
    const instance=getCurrentInstance();let cleanupView,root,unwatch,visibilityObserver,unwatchFlags;
    const entry={post:()=>postData.value,root:()=>root};
    function update({postId,change}){
        const post=postData.value;if(post?.id!==postId)return;
        if(change.unavailable){post.meta.engagement_unavailable=true;return;}
        post.meta.engagement_unavailable=false;
        applyPostSnapshot(post,change,pending.has(postId));
    }
    function track(){
        cleanupView?.();visibilityObserver?.disconnect();
        const el=instance?.refs?.engagementRootRef || instance?.refs?.reelRootRef || instance?.refs?.publicationRootRef || instance?.proxy?.$el;
        root=el?.nodeType===1 ? (el.closest('[data-campaign-id]')||el) : null;
        if(root && window.IntersectionObserver){visibilityObserver=new IntersectionObserver(([e])=>{if(e?.isIntersecting && postData.value?.meta?.post_engagement?.sync)notify([postData.value.id]);});visibilityObserver.observe(root);}
        if(root)cleanupView=observeQualifiedView(root,()=>postData.value,root.dataset.campaignPlacement || root.dataset.postSurface || (root.matches('[data-reel-id]')?'reels':'feed'));
    }
    onMounted(()=>{
        entries.add(entry);colibriEventBus.on(eventName,update);
        if(postData.value?.meta?.post_engagement?.sync){start();notify([postData.value.id]);}
        unwatchFlags=watch(()=>postData.value?.meta?.post_engagement?.sync,enabled=>{if(enabled){start();notify([postData.value.id]);}});
        track();unwatch=watch(()=>postData.value?.id,track,{flush:'post'});
    });
    onUnmounted(()=>{cleanupView?.();visibilityObserver?.disconnect();unwatch?.();unwatchFlags?.();entries.delete(entry);colibriEventBus.off(eventName,update);stop();});
}
