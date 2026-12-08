import { readFileSync, writeFileSync } from 'node:fs';

const spec = JSON.parse(readFileSync(new URL('../../resources/api/x-change-partner-api.openapi.json', import.meta.url)));
const pathFor = (path, method) => {
  if (!spec.paths?.[path]?.[method.toLowerCase()]) throw new Error(`OpenAPI operation missing: ${method} ${path}`);
  return `{{base_url}}/api/partner/v1${path.replace('{code}', '{{pay_code}}').replace('{reference}', '{{attempt_reference}}')}`;
};
const lines = text => text.trim().split('\n');
const event = (listen, script) => ({ listen, script: { type: 'text/javascript', exec: lines(script) } });
const headers = [{ key: 'Accept', value: 'application/json' }, { key: 'Authorization', value: 'Bearer {{access_token}}' }];
const jsonHeaders = [...headers, { key: 'Content-Type', value: 'application/json' }];
const request = (name, method, path, description, opts = {}) => ({
  name, request: { method, header: [...(opts.json ? jsonHeaders : headers), ...(opts.key ? [{ key: 'Idempotency-Key', value: `{{${opts.key}}}` }] : [])], url: pathFor(path, method), description, ...(opts.json ? { body: { mode: 'raw', raw: '{}' } } : {}) },
  ...(opts.scripts ? { event: opts.scripts } : {}),
});
const setup = `
const cv = pm.collectionVariables;
const stop = message => { pm.execution.skipRequest(); throw new Error(message); };
if (!cv.get('sale_reference')) {
  const sale = 'pos-' + pm.variables.replaceIn('{{$guid}}');
  cv.set('sale_reference', sale);
  cv.set('issue_key', sale + '-issue');
  cv.set('qr_key', sale + '-qr');
  cv.set('cancel_key', sale + '-cancel');
}
const raw = String(cv.get('sale_amount') || '').trim();
if (!/^(?:0|[1-9]\\d*)(?:\\.\\d{1,2})?$/.test(raw) || Number(raw) <= 0) stop('Enter a positive PHP amount with at most two decimal places.');
const mobile = String(cv.get('payer_mobile') || '').trim();
const provider = String(cv.get('payment_provider') || 'netbank').trim();
const connection = String(cv.get('webhook_connection') || '').trim();
const path = String(cv.get('webhook_path') || '').trim();
const existing = cv.get('frozen_sale');
if (existing && (JSON.parse(existing).amount !== raw || JSON.parse(existing).mobile !== mobile || JSON.parse(existing).connection !== connection || JSON.parse(existing).path !== path || JSON.parse(existing).provider !== provider)) stop('This sale is frozen. Finish or resolve it before starting another sale.');
if (!existing) cv.set('frozen_sale', JSON.stringify({amount: raw, mobile, connection, path, provider}));
`;
const body = `
const cv = pm.collectionVariables;
if (!cv.get('frozen_sale') || !cv.get('sale_reference')) { pm.execution.skipRequest(); throw new Error('Run the estimate first.'); }
const sale = JSON.parse(cv.get('frozen_sale'));
const payload = {voucher_type:'payable', external_reference:cv.get('sale_reference'), target_amount:Number(sale.amount), count:1, cash:{amount:0,currency:'PHP',settlement_rail:'INSTAPAY',validation:sale.mobile ? {mobile:sale.mobile,country:'PH'} : {country:'PH'}},inputs:{fields:[]},feedback:{email:null,mobile:null,webhook:null},rider:{message:'POS payment',url:null,splash:null},execution:{schema:'voucher.execution.v2'}};
if (sale.connection) { const delivery={method:'POST',connection:sale.connection,payload:{external_reference:'{{external_reference}}',amount_minor:'{{amount_minor}}',currency:'{{currency}}'}}; if (sale.path) delivery.path=sale.path; payload.execution={schema:'voucher.execution.v2',events:{subscriptions:[{event:'payment.collected',delivery}]}}; }
// Preserve x-change event placeholders through Postman's own variable substitution.
const ob=String.fromCharCode(92)+'u007b', cb=String.fromCharCode(92)+'u007d';
let encoded=JSON.stringify(payload);
for (const name of ['external_reference','amount_minor','currency']) encoded=encoded.split('{{'+name+'}}').join(ob+ob+name+cb+cb);
pm.request.body.update(encoded);
`;
const bind = (...keys) => keys.map(key => `if (!pm.collectionVariables.get('${key}')) { pm.execution.skipRequest(); throw new Error('Missing sale ${key}.'); }\npm.variables.set('${key}', pm.collectionVariables.get('${key}'));`).join('\n');
const ok = `pm.test('Request succeeded', () => pm.expect(pm.response.code).to.be.oneOf([200,201]));`;
const token = {name:'01 · Get access token',request:{method:'POST',url:'{{base_url}}/oauth/token',header:[{key:'Accept',value:'application/json'},{key:'Content-Type',value:'application/x-www-form-urlencoded'}],body:{mode:'urlencoded',urlencoded:[{key:'grant_type',value:'client_credentials'},{key:'client_id',value:'{{client_id}}'},{key:'client_secret',value:'{{client_secret}}'},{key:'scope',value:'pay-codes:estimate pay-codes:issue pay-codes:pay pay-codes:read pay-codes:cancel'}]},description:'Obtain a short-lived token. Run again after expiry; never share the response.'},event:[event('test', `${ok}\nif (pm.response.code === 200) pm.environment.set('access_token', pm.response.json().access_token);`)]};
const estimate = request('02 · Estimate sale fee','POST','/pay-code-estimates','Set sale_amount and optional payer_mobile in collection variables. This estimate does not issue a Pay Code. Review the returned fee before proceeding.',{json:true,scripts:[event('prerequest',setup+'\n'+body.replace('const cv = pm.collectionVariables;','')),event('test',`${ok}\nif (pm.response.code === 200) pm.collectionVariables.set('estimate_sale_reference',pm.collectionVariables.get('sale_reference'));`)]});
const issue = request('03 · Issue Pay Code','POST','/pay-codes','Live mutation: issues a payable Pay Code and may charge an issuance fee. Retry the same request with its unchanged key if the response is lost.',{json:true,key:'issue_key',scripts:[event('prerequest',`if (!pm.collectionVariables.get('sale_reference') || pm.collectionVariables.get('estimate_sale_reference') !== pm.collectionVariables.get('sale_reference')) { pm.execution.skipRequest(); throw new Error('Obtain and review the estimate first.'); }\n`+bind('issue_key')+'\n'+body),event('test',`${ok}\nif ([200,201].includes(pm.response.code)) { const code = pm.response.json()?.data?.code; if (!code) throw new Error('No Pay Code in response'); pm.collectionVariables.set('pay_code',code); }`)]});
const qr = request('04 · Create payment QR','POST','/pay-codes/{code}/payment-attempts','Creates payment instructions, not a payment. Retry with the same key after an uncertain response. Scan the visualized QR only once after checking the amount and recipient.',{json:true,key:'qr_key',scripts:[event('prerequest',`if (!pm.collectionVariables.get('pay_code') || !pm.collectionVariables.get('frozen_sale')) { pm.execution.skipRequest(); throw new Error('Issue the Pay Code first.'); }\n${bind('pay_code','qr_key')}\nconst sale=JSON.parse(pm.collectionVariables.get('frozen_sale'));\npm.request.body.update(JSON.stringify({provider:sale.provider}));`),event('test',`${ok}\nif ([200,201].includes(pm.response.code)) { const a=pm.response.json()?.data?.attempt; if (!a?.reference || !a?.qr_code?.base64_payload || !Number.isInteger(a.amount_minor) || a.currency !== 'PHP') throw new Error('QR instructions missing'); pm.collectionVariables.set('attempt_reference',a.reference); pm.collectionVariables.set('attempt_amount_minor',String(a.amount_minor)); pm.visualizer.set('<h2>QR Ph payment</h2><p>Confirm the recipient and amount. Pay once.</p><img alt="Payment QR" style="max-width:320px" src="data:image/png;base64,{{qr}}">',{qr:a.qr_code.base64_payload}); }`)]});
const statusScript = `
pm.collectionVariables.set('payment_state','temporarily_unavailable');
${ok}
if (pm.response.code === 200) {
 const data=pm.response.json()?.data;
 if (!data || data.reference !== pm.collectionVariables.get('attempt_reference') || data.code !== pm.collectionVariables.get('pay_code')) throw new Error('Attempt does not match this sale.');
 pm.collectionVariables.set('payment_state',data.state);
 pm.collectionVariables.set('payment_amount_minor',String(data.amount_minor));
 pm.collectionVariables.set('payment_currency',data.currency);
}
`;
const status = request('05 · Check payment','GET','/pay-codes/{code}/payment-attempts/{reference}','Reads the persisted attempt status; it does not force a provider check. Reconnect and repeat after a timeout. Awaiting, expired, or unreachable does not prove no payment occurred.',{scripts:[event('prerequest',bind('pay_code','attempt_reference')),event('test',statusScript)]});
const complete = request('06 · Simulate completing a settled sale','GET','/pay-codes/{code}/payment-attempts/{reference}','Simulation only: checks this attempt and records local completion once. No physical POS or machine is controlled.',{scripts:[event('prerequest',bind('pay_code','attempt_reference')),event('test',`${statusScript}\nif (pm.response.code === 200) { const d=pm.response.json().data; const expected=pm.collectionVariables.get('attempt_amount_minor'); if (!expected || d.state !== 'settled' || d.currency !== 'PHP' || String(d.amount_minor) !== String(expected)) throw new Error('Sale is not eligible for simulated completion.'); const ref=pm.collectionVariables.get('sale_reference'); if (pm.collectionVariables.get('completed_sale_reference') === ref) console.log('Already completed; no second action.'); else { pm.collectionVariables.set('completed_sale_reference',ref); console.log('Simulated sale completed once.'); } }`)]});
const cancel = request('Alternative · Cancel before creating a QR','POST','/pay-codes/{code}/cancellation','Cancel only before payment instructions exist. Once a QR has been issued or creation is uncertain, stop and resolve payment first; a status read does not rule out a delayed payment.',{json:true,key:'cancel_key',scripts:[event('prerequest',`if (!pm.collectionVariables.get('pay_code') || pm.collectionVariables.get('attempt_reference') || pm.collectionVariables.get('qr_requested') === 'true') { pm.execution.skipRequest(); throw new Error('No Pay Code or QR may exist. Resolve payment before cancellation.'); }\n${bind('pay_code','cancel_key')}\npm.request.body.update(JSON.stringify({reason:'POS sale cancelled before QR issuance'}));`),event('test',ok)]});
// Record that a QR was requested before the network call, even if it times out.
qr.event[0].script.exec.unshift("pm.collectionVariables.set('qr_requested','true');");
const collection={info:{name:'x-change Partner API — POS Payment Journey',description:'A guided POS simulation. Use testing credentials first; live issuance can charge fees. See docs/partner-api/POS_POSTMAN_GUIDE.md. Webhook connections must already be configured in Cockpit.',schema:'https://schema.getpostman.com/json/collection/v2.1.0/collection.json'},variable:[{key:'sale_amount',value:'10.00'},{key:'payment_provider',value:'netbank'},{key:'payer_mobile',value:''},{key:'webhook_connection',value:''},{key:'webhook_path',value:''}],item:[token,estimate,issue,qr,status,complete,cancel]};
writeFileSync(new URL('../../resources/api/x-change-pos-payment.postman_collection.json',import.meta.url),JSON.stringify(collection,null,2)+'\n');
