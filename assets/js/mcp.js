(() => {
 const root=document.querySelector('.pcm.wrap');
 if(!root)return;
 const el=id=>document.getElementById('pcm-'+id);
 function syncAuth(){
  const f=el('test'),basic=f.elements.namedItem('method').value==='basic';
  el('account-label').hidden=!basic;f.account.required=basic;
  el('test-label').textContent=basic?'Application Password':'MCP API key';
 }
 function show(){
  const tab=['users','connect','activity'].includes(location.hash.slice(1))?location.hash.slice(1):'server';
  root.querySelectorAll(':scope > section').forEach(s=>s.hidden=s.id!==tab);
  root.querySelectorAll('.pcm-head nav a').forEach(a=>a.setAttribute('aria-current',a.hash==='#'+tab?'page':'false'));
  el('notice').hidden=true;
  el('test').reset(); syncAuth();
  window.scrollTo(0,0);
 }
 window.addEventListener('hashchange',show);show();
 const note=message=>{if(el('add-user')?.open){el('form-error').hidden=false;el('form-error').textContent=message;return;}el('notice').textContent=message;el('notice').hidden=false;el('notice').scrollIntoView({block:'nearest'});};
 if(sessionStorage.getItem('pfc-mcp-saved')){sessionStorage.removeItem('pfc-mcp-saved');note('Changes saved.');}
 root.querySelectorAll('[data-op]').forEach(form=>form.onsubmit=async e=>{
  e.preventDefault();
  const op=form.dataset.op;
  if((op==='revoke'||op==='revoke_token')&&!confirm(op==='revoke_token'?'Revoke this MCP API key immediately?':'Revoke this WordPress Application Password immediately?'))return;
  if(op==='issue'&&!confirm('This creates a WordPress Application Password with all the permissions of this account. Continue?'))return;
  const body=new FormData(form);
  body.set('token',root.dataset.token);body.set('action','pfc_mcp_admin');body.set('op',op);body.set('uid',form.dataset.uid||'');
  const button=form.querySelector('button');button.disabled=true;
  try{
   const res=await fetch(window.ajaxurl,{method:'POST',body,redirect:'error',mode:'same-origin',cache:'no-store'});
   const reply=await res.json();
   if(!reply.success){note(typeof reply.data==='string'?reply.data:'Session expired. Refresh the page.');return;}
   if(op==='issue'||op==='issue_token'){
    el('secret-title').textContent=op==='issue_token'?'MCP API key created':'Application Password created';
    el('who').textContent='Username: '+reply.data.login;el('key').value=reply.data.password;
    el('dialog').showModal();return;
   }
   sessionStorage.setItem('pfc-mcp-saved','1');location.reload();
  }catch{note('Could not verify the result. Refresh before retrying.');}
  finally{button.disabled=false;}
 });
 el('close').onclick=()=>el('dialog').close();
 el('dialog').onclose=()=>{el('key').value='';location.reload();};
 root.querySelectorAll('[data-copy]').forEach(btn=>btn.onclick=async()=>{
  const input=document.getElementById(btn.dataset.copy),text=btn.textContent;
  try{await navigator.clipboard.writeText(input.value);btn.textContent='Copied';}
  catch{input.select();btn.textContent='Press Ctrl+C to copy';}
  setTimeout(()=>btn.textContent=text,2500);
 });
 el('test').elements.namedItem('method').onchange=syncAuth;
 el('claude-download').onclick=()=>{
  const a=document.createElement('a');
  a.href=URL.createObjectURL(new Blob([el('claude').value],{type:'application/json'}));
  a.download='.mcp.json';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000);
 };
 el('download').onclick=()=>{
  const a=document.createElement('a');
  a.href=URL.createObjectURL(new Blob([el('config').value],{type:'text/plain'}));
  a.download='performance-console.toml';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000);
 };
 const add=el('add-user');
 if(add){
  el('add').onclick=()=>{el('form-error').hidden=true;add.showModal();};
  el('cancel').onclick=()=>add.close();
  add.querySelectorAll('[data-mode]').forEach(btn=>btn.onclick=()=>{
   add.querySelectorAll('form').forEach(f=>f.hidden=f.dataset.op!==btn.dataset.mode);
   add.querySelectorAll('[data-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b===btn)));
   el('form-error').hidden=true;
   add.querySelector('form:not([hidden]) input').focus();
  });
 }
 if(el('filter'))el('filter').oninput=e=>{
  let matches=0;
  root.querySelectorAll('.pcm-user').forEach(row=>{
   row.hidden=!row.querySelector('.pcm-person').textContent.toLowerCase().includes(e.target.value.trim().toLowerCase());
   if(!row.hidden)matches++;
  });
  el('none').hidden=matches!==0;
 };
 el('test').onsubmit=async e=>{
  e.preventDefault();
  const f=e.target, result=el('result'), url=new URL(el('url').value);
  result.textContent='Checking connection…';
  try{
   if(url.origin!==location.origin||(!window.isSecureContext&&!['127.0.0.1','localhost'].includes(url.hostname)))throw Error('Open WordPress on the same HTTPS origin as the endpoint.');
   const auth=f.elements.namedItem('method').value==='bearer'?'Bearer '+f.secret.value.trim():'Basic '+btoa(Array.from(new TextEncoder().encode(f.account.value+':'+f.secret.value),b=>String.fromCharCode(b)).join(''));
   f.secret.value='';
   const rpc=async(method,params,version,id=1)=>{
   const r=await fetch(url,{method:'POST',redirect:'error',credentials:'omit',mode:'same-origin',cache:'no-store',
    headers:{Authorization:auth,'Content-Type':'application/json',Accept:'application/json, text/event-stream',...(version?{'MCP-Protocol-Version':version}:{})},
    body:JSON.stringify({jsonrpc:'2.0',...(id!==null?{id}:{}),method,params})});
   if(!r.ok)throw Error('HTTP '+r.status+'. Check the server status, credentials, permissions and proxy configuration.');
   if(id===null)return;
   const data=await r.json();
   if(data.error||!data.result)throw Error(data.error?.message||'Invalid MCP response.');
   return data;
   };
   const init=await rpc('initialize',{protocolVersion:'2025-11-25',capabilities:{},clientInfo:{name:'Performance Console connection test',version:'1'}},null);
   const v=init.result.protocolVersion;
   await rpc('notifications/initialized',{},v,null);
   const data=await rpc('tools/list',{},v);
   result.textContent='Connected ('+v+'). Available tools: '+data.result.tools.map(t=>t.name).join(', ');
  }catch(err){result.textContent=err.message;}
  finally{f.secret.value='';}
 };
})();
