// Path: tests/migration/announce_transfer.cjs
// 機能: 架空IDで印の対応、競合・改ざん・保存失敗時の保持を検証する。ネットワーク通信なし。
'use strict';
const assert=require('node:assert/strict'),api=require('../../public/manage/assets/announce-transfer.js');
let cases=0; const check=fn=>{fn();cases++;};
function storage(values={}) { const m=new Map(Object.entries(values)); return {getItem:k=>m.has(k)?m.get(k):null,setItem:(k,v)=>m.set(k,v),removeItem:k=>m.delete(k),values:m}; }
const src=storage({rerun_20:'[1,0]',absent_20:'[2]',unrelated:'keep'}),entryIds=[501,502,503];
const saved=api.capture(src,20,entryIds),text=JSON.stringify(saved);
check(()=>assert.deepEqual(saved.rerun,[502,501]));
check(()=>assert.deepEqual(saved.absent,[503]));
check(()=>assert.equal(src.getItem('unrelated'),'keep'));
const dest=storage({unrelated:'keep'});api.apply(dest,api.plan(text,dest,20,entryIds));
check(()=>assert.equal(dest.getItem('rerun_20'),'[1,0]'));
check(()=>assert.equal(dest.getItem('absent_20'),'[2]'));
check(()=>assert.equal(dest.getItem('unrelated'),'keep'));
check(()=>assert.equal(api.plan(text,dest,20,entryIds).length,2));
check(()=>assert.throws(()=>api.plan(text,dest,21,entryIds)));
check(()=>assert.throws(()=>api.plan(text,dest,20,[502,501,503])));
check(()=>assert.throws(()=>api.plan(text,dest,20,[501,502])));
for(const value of [{...saved,version:2},{...saved,event_id:'20'},{...saved,extra:'<script>'},{...saved,rerun:[501,501]},{...saved,absent:[999]},{...saved,entry_ids:[501,501]},{...saved,rerun:[-1]},{...saved,rerun:[Infinity]},null,[]]){
 check(()=>{const before=[...dest.values];assert.throws(()=>api.plan(JSON.stringify(value),dest,20,entryIds));assert.deepEqual([...dest.values],before);});
}
check(()=>assert.throws(()=>api.plan('{',dest,20,entryIds)));
check(()=>assert.throws(()=>api.plan(' '.repeat(262145),dest,20,entryIds)));
check(()=>assert.throws(()=>api.capture(storage({rerun_20:'[-1]'}),20,entryIds)));
check(()=>assert.throws(()=>api.plan(text,storage({rerun_20:'[0]'}),20,entryIds)));
check(()=>{const s=storage(),p=api.plan(text,s,20,entryIds);s.setItem('rerun_20','[2]');assert.throws(()=>api.apply(s,p));assert.equal(s.getItem('rerun_20'),'[2]');});
check(()=>{const s=storage(),p=api.plan(text,s,20,entryIds),set=s.setItem;s.setItem=(k,v)=>{if(k==='absent_20')throw Error('quota');set(k,v);};assert.throws(()=>api.apply(s,p));assert.equal(s.getItem('rerun_20'),null);});
console.log(JSON.stringify({status:'PASS',cases,production_connections:0}));
