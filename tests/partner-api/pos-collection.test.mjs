import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const collection = JSON.parse(readFileSync(new URL('../../resources/api/x-change-pos-payment.postman_collection.json', import.meta.url)));
const script = (index, type) => collection.item[index].event.find(e => e.listen === type).script.exec.join('\n');
const scope = initial => {
  const values = {...initial}; let raw = ''; let skipped = false; const env = {}; const local = {};
  const pm = { collectionVariables:{get:k=>values[k],set:(k,v)=>{values[k]=v;}}, environment:{set:(k,v)=>{env[k]=v;}}, variables:{set:(k,v)=>{local[k]=v;},replaceIn:()=> '12345678-aaaa-4000-8000-123456789abc'}, request:{body:{update:v=>{raw=v;}}}, execution:{skipRequest:()=>{skipped=true;}}, response:{code:200,json:()=>({})}, test:(_name,fn)=>fn(), expect:value=>({to:{be:{oneOf:choices=>assert.ok(choices.includes(value))}}}), visualizer:{set:()=>{}} };
  return {values,pm,env,local,get raw(){return raw;},get skipped(){return skipped;}};
};
const run=(text,pm)=>vm.runInNewContext(text,{pm,console,Number,JSON,String,Math,Error});

test('generated operations and scripts match the package contract',()=>{
 const spec=JSON.parse(readFileSync(new URL('../../resources/api/x-change-partner-api.openapi.json',import.meta.url)));
 assert.equal(collection.item.length,7);
 for(const item of collection.item.slice(1)) {
  let path=item.request.url.replace('{{base_url}}/api/partner/v1','').replace('{{pay_code}}','{code}').replace('{{attempt_reference}}','{reference}');
  assert.ok(spec.paths[path]?.[item.request.method.toLowerCase()],path);
  for(const e of item.event || []) new vm.Script(e.script.exec.join('\n'));
 }
});
test('sale and retry identifiers stay stable and webhook placeholders survive serialization',()=>{
 const s=scope({sale_amount:'10.00',webhook_connection:'demo',webhook_path:'/callback'});
 run(script(1,'prerequest'),s.pm); const first={...s.values}; const body=JSON.parse(s.raw);
 assert.equal(body.external_reference,first.sale_reference); assert.equal(body.target_amount,10);
 assert.equal(body.execution.events.subscriptions[0].delivery.payload.amount_minor,'{{amount_minor}}');
 assert.ok(!s.raw.includes('{{amount_minor}}')); assert.equal(body.execution.events.subscriptions[0].delivery.path,'/callback');
 run(script(1,'prerequest'),s.pm); assert.equal(s.values.issue_key,first.issue_key); assert.equal(s.values.qr_key,first.qr_key);
 s.values.sale_amount='11.00'; assert.throws(()=>run(script(1,'prerequest'),s.pm),/frozen/); assert.equal(s.skipped,true);
});
test('without a webhook connection issuance omits subscriptions',()=>{
 const s=scope({sale_amount:'10.00'}); run(script(1,'prerequest'),s.pm); assert.equal(JSON.parse(s.raw).execution.events,undefined);
});
test('an uncertain QR request blocks automatic cancellation',()=>{
 const s=scope({pay_code:'ABCD',qr_key:'sale-qr',frozen_sale:JSON.stringify({provider:'qrph_simulator'})}); run(script(3,'prerequest'),s.pm); assert.equal(JSON.parse(s.raw).provider,'qrph_simulator'); assert.equal(s.values.qr_requested,'true');
 assert.throws(()=>run(script(6,'prerequest'),s.pm),/Resolve payment/); assert.equal(s.skipped,true);
});
test('only a matching settled payment completes the simulated sale, once',()=>{
 const s=scope({sale_reference:'sale-1',pay_code:'ABCD',attempt_reference:'attempt-1',attempt_amount_minor:'1000'});
 let state='awaiting_payment'; s.pm.response.json=()=>({data:{reference:'attempt-1',code:'ABCD',state,amount_minor:1000,currency:'PHP'}});
 assert.throws(()=>run(script(5,'test'),s.pm),/not eligible/); assert.equal(s.values.completed_sale_reference,undefined);
 state='settled'; run(script(5,'test'),s.pm); run(script(5,'test'),s.pm); assert.equal(s.values.completed_sale_reference,'sale-1');
 s.pm.response.code=503; assert.throws(()=>run(script(5,'test'),s.pm)); assert.equal(s.values.completed_sale_reference,'sale-1');
 assert.equal(s.values.payment_state,'temporarily_unavailable');
});
test('issuance is blocked before an estimate and different attempts are rejected',()=>{
 const s=scope({sale_reference:'sale-1',pay_code:'ABCD',attempt_reference:'attempt-1',attempt_amount_minor:'1000'});
 assert.throws(()=>run(script(2,'prerequest'),s.pm),/estimate/); assert.equal(s.skipped,true);
 s.pm.response.json=()=>({data:{reference:'other',code:'ABCD',state:'settled',amount_minor:1000,currency:'PHP'}});
 assert.throws(()=>run(script(5,'test'),s.pm),/does not match/); assert.equal(s.values.completed_sale_reference,undefined);
});

test('request-local sale identifiers defeat stale environment variables',()=>{
 const s=scope({pay_code:'YSCJ',attempt_reference:'new-attempt',qr_key:'new-qr',issue_key:'new-issue',cancel_key:'new-cancel',frozen_sale:JSON.stringify({provider:'netbank'})});
 Object.assign(s.env,{pay_code:'C5FL',attempt_reference:'old-attempt',qr_key:'old-qr',issue_key:'old-issue',cancel_key:'old-cancel'});
 run(script(3,'prerequest'),s.pm); assert.equal(s.local.pay_code,'YSCJ'); assert.equal(s.local.qr_key,'new-qr');
 run(script(4,'prerequest'),s.pm); assert.equal(s.local.attempt_reference,'new-attempt');
 const absent=scope({pay_code:'YSCJ'}); assert.throws(()=>run(script(4,'prerequest'),absent.pm),/Missing sale attempt_reference/); assert.equal(absent.skipped,true);
});
