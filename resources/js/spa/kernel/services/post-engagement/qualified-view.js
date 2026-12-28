import { createEventUuid } from '@/kernel/services/events/contract.js';
import { ingestTimelineTelemetryEvents } from '@/kernel/services/events/index.js';

export function observeQualifiedView(root, post, surface = 'feed') {
    if(!window.IntersectionObserver)return ()=>{};
    let observer, media, ratio=0, since=null, lastClock=null, played=0, sent=false, exposure=createEventUuid();
    const reset=()=>{ since=null; lastClock=null; played=0; };
    const interrupt=['pause','waiting','seeking','emptied'];
    interrupt.forEach(event=>root.addEventListener(event,reset,true));
    document.addEventListener('visibilitychange',reset);
    const timer=setInterval(()=>{
        const p=post();
        if(sent || !p?.meta?.post_engagement || !(p.meta.post_engagement.qualified_views || p.meta.post_engagement.view_shadow))return;
        const image=[...root.querySelectorAll('img')].filter(img=>img.clientWidth>96).sort((a,b)=>b.clientWidth*b.clientHeight-a.clientWidth*a.clientHeight)[0];
        const target=root.querySelector('video') || image || root;
        if(media!==target){
            observer?.disconnect(); reset();ratio=0;media=target;
            observer=new IntersectionObserver(([entry])=>{ratio=entry?.intersectionRatio||0;if(ratio<.5)reset();},{threshold:[0,.5]});
            observer.observe(media);return;
        }
        const video=media.tagName==='VIDEO' ? media : null;
        if(document.hidden || ratio<.5 || (p.type==='video' && (!video || video.paused || video.seeking || video.readyState<3))
            || (media.tagName==='IMG' && (!media.complete || !media.naturalWidth))){reset();return;}
        const time=performance.now(); since??=time;
        if(video){
            const clock=video.currentTime;
            if(lastClock!==null){const delta=clock-lastClock;if(delta<0 || delta>.75){reset();lastClock=clock;return;}played+=delta;}
            lastClock=clock;
        }
        const visible=time-since;
        if(visible<3000 || (video && played<3))return;
        sent=true;
        ingestTimelineTelemetryEvents([{event_type:'qualified_view',post_id:p.id,surface,
            event_id:createEventUuid(),exposure_id:exposure,viewport_ratio:ratio,visible_ms:Math.floor(visible),
            watch_time_seconds:video?played:0,is_playing:Boolean(video)}]);
    },250);
    return ()=>{clearInterval(timer);observer?.disconnect();document.removeEventListener('visibilitychange',reset);interrupt.forEach(event=>root.removeEventListener(event,reset,true));};
}
