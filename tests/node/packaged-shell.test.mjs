import test from 'node:test';
import assert from 'node:assert/strict';
import { readShellSnapshot, safeStartupPosts, shellCacheKey } from '../../resources/js/spa/kernel/services/packaged-shell/cache.js';
const now=1000000;
const entry={schema:1,timestamp:now,viewer:'7',user:{id:7},policy:'v1:general',embeds:{},posts:[]};
const storage=value=>({getItem:key=>{assert.equal(key,shellCacheKey);return JSON.stringify(value);}});
test('shell cache refuses stale, future, malformed and cross-viewer snapshots',()=>{
 for(const value of [null,{}, {...entry,schema:2},{...entry,timestamp:'invalid'},{...entry,timestamp:now+1},{...entry,timestamp:now-86400001},{...entry,user:{id:8}},{...entry,policy:''}])assert.equal(readShellSnapshot(storage(value),now),null);
 assert.equal(readShellSnapshot(storage(entry),now).viewer,'7');
 assert.equal(readShellSnapshot({getItem(){throw new Error('denied')}},now),null);
});
test('only explicitly safe cards are cached and old permissions never authorize actions',()=>{
 const card={id:1,type:'text',meta:{startup_cacheable:true,permissions:{can_edit:true,can_like:true}}};
 const result=safeStartupPosts([card,{...card,id:2,meta:{...card.meta,is_sensitive:true}},{...card,id:3,meta:{...card.meta,is_optimistic:true}},{...card,id:4,meta:{}},{...card,id:5,meta:{...card.meta,is_quoting:true}},...Array.from({length:4},(_,i)=>({...card,id:10+i}))]);
 assert.deepEqual(result.map(p=>p.id),[1,10,11]);
 assert.deepEqual(result[0].meta.permissions,{can_edit:false,can_like:false});
 assert.equal(card.meta.permissions.can_edit,true);
});

test('configuration refresh never extends the age of saved posts',()=>{
 const value={...entry,postsTimestamp:now-86400001,posts:[{id:1,type:'text',meta:{startup_cacheable:true}}]};
 assert.deepEqual(readShellSnapshot(storage(value),now).posts,[]);
});
