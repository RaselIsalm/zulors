import {test} from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
test('lost viewability acknowledgments retry the same delivery on 503 and stop after success',async()=>{
 const source=fs.readFileSync(new URL('../../resources/js/spa/kernel/services/media/ad-viewability.js',import.meta.url),'utf8').replace(/^import .*;\n/gm,'').replace('export function','function');
 let interval,now=0,attempts=0,cleanup;const retries=[],events=[];
 const img={tagName:'IMG',complete:true,naturalWidth:100,dataset:{adCreativeId:'5'},querySelector:()=>null};
 const element={querySelector:selector=>selector==='[data-ad-creative-id]'?img:null,addEventListener(){},removeEventListener(){}};
 const ad={id:1,delivery_id:'stable-delivery',delivery_measurement_enabled:true,delivery_creative_version:'v'};
 const api=()=>({ads(){return this},params(){return this},with(payload){this.payload=payload;return this},sendTo(path){assert.equal(path,'deliveries/stable-delivery/viewable');attempts++;return attempts===1?Promise.reject({response:{status:503}}):Promise.resolve({data:{}})}});
 const IO=class{constructor(cb){this.cb=cb}observe(){this.cb([{intersectionRatio:1}])}disconnect(){}};
 const window={IntersectionObserver:IO,setInterval(fn){interval=fn;return 1},clearInterval(){},setTimeout(fn){retries.push(fn);return 2},clearTimeout(){}};
 const document={hidden:false,addEventListener(){},removeEventListener(){}};
 new Function('watch','colibriAPI','ingestTimelineTelemetryEvents','window','document','performance','IntersectionObserver',source+';return useAdViewability;')((get,fn)=>fn(get(),null,c=>cleanup=c),api,e=>events.push(...e),window,document,{now:()=>now},IO)({value:element},()=>ad,'feed');
 now=1200;interval();await new Promise(setImmediate);assert.equal(attempts,1);assert.equal(retries.length,1);retries.shift()();await new Promise(setImmediate);assert.equal(attempts,2);assert.equal(events.filter(e=>e.event_type==='ad_exposure').length,1);cleanup();
});
