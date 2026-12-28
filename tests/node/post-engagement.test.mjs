import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {applyPostSnapshot,acceptPostMutationResponse} from '../../resources/js/spa/kernel/services/post-engagement/state.js';

const post=()=>({id:1,engagement_version:4,comments_count:{raw:2},relations:{reactions:[]},meta:{activity:{bookmarked:false}}});
test('out of order snapshots cannot overwrite a newer post state or an optimistic mutation',()=>{
    const p=post();assert.equal(applyPostSnapshot(p,{engagement_version:3,comments_count:{raw:0}}),false);
    assert.equal(applyPostSnapshot(p,{engagement_version:5,comments_count:{raw:9}},true),false);
    assert.equal(p.comments_count.raw,2);
    assert.equal(applyPostSnapshot(p,{engagement_version:5,comments_count:{raw:3},reactions:[{total:1}],bookmarked:true}),true);
    assert.equal(p.comments_count.raw,3);assert.equal(p.meta.activity.bookmarked,true);
    assert.equal(acceptPostMutationResponse(p,{data:{meta:{engagement_version:4}}}),false);
    assert.equal(acceptPostMutationResponse(p,{data:{meta:{engagement_version:6}}}),true);
});

function tracker(video=false){
    let tick,observer,time=0,uuid=0;
    const events=[];const listeners={};const document={hidden:false,addEventListener:(n,f)=>listeners[n]=f,removeEventListener:()=>{}};
    const media=video?{tagName:'VIDEO',paused:false,seeking:false,readyState:4,currentTime:0}:{tagName:'IMG',clientWidth:300,clientHeight:200,complete:true,naturalWidth:300};
    const root={querySelector:()=>video?media:null,querySelectorAll:()=>video?[]:[media],addEventListener:(n,f)=>listeners[n]=f,removeEventListener:()=>{}};
    const source=fs.readFileSync(new URL('../../resources/js/spa/kernel/services/post-engagement/qualified-view.js',import.meta.url),'utf8').replace(/^import .*;\n/gm,'').replace('export function','function');
    const observe=new Function('createEventUuid','ingestTimelineTelemetryEvents','IntersectionObserver','window','document','performance','setInterval','clearInterval',source+'\nreturn observeQualifiedView;')(
        ()=>String(++uuid),rows=>events.push(...rows),class{constructor(fn){observer=fn;}observe(){}disconnect(){}},{IntersectionObserver:true},document,{now:()=>time},fn=>{tick=fn;return 1;},()=>{});
    const p={id:1,type:video?'video':'image',meta:{post_engagement:{qualified_views:true}}};
    const cleanup=observe(root,()=>p,'feed');
    tick();observer([{intersectionRatio:.8}]);
    const advance=(ms)=>{for(let i=0;i<ms;i+=250){time+=250;if(video)media.currentTime+=.25;tick();}};
    return {events,media,document,listeners,advance,ratio:n=>observer([{intersectionRatio:n}]),cleanup};
}
test('qualified image views need uninterrupted 50 percent visibility for three seconds and fire once',()=>{
    const t=tracker();t.advance(2500);assert.equal(t.events.length,0);t.ratio(.4);t.advance(1000);t.ratio(.7);t.advance(3500);
    assert.equal(t.events.length,1);assert.equal(t.events[0].event_type,'qualified_view');t.advance(10000);assert.equal(t.events.length,1);t.cleanup();
});
test('background and paused video never qualify, and buffering interrupts the visibility window',()=>{
    const t=tracker(true);t.media.paused=true;t.advance(5000);assert.equal(t.events.length,0);
    t.media.paused=false;t.document.hidden=true;t.advance(5000);assert.equal(t.events.length,0);
    t.document.hidden=false;t.advance(2000);t.listeners.waiting();t.media.readyState=2;t.advance(4000);assert.equal(t.events.length,0);
    t.media.readyState=4;t.advance(4000);assert.equal(t.events.length,1);assert.ok(t.events[0].watch_time_seconds>=3);t.cleanup();
});

test('older full publication updates preserve newer engagement while accepting content changes', async()=>{
    const {preserveNewerEngagement}=await import('../../resources/js/spa/kernel/services/post-engagement/state.js');
    const p=post();p.content='old';
    const next=preserveNewerEngagement(p,{...post(),engagement_version:2,content:'edited',comments_count:{raw:0}});
    assert.equal(next.content,'edited');assert.equal(next.comments_count.raw,2);assert.equal(next.engagement_version,4);
});
