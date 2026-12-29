// Fleet SEO. Enhance only this server-authorized report. Keep forms and edited fields intact.
(()=>{
 const root=document.currentScript.parentElement;
 const one=(node,q)=>node?.querySelector(q), many=(node,q)=>Array.from(node?.querySelectorAll(q)||[]);
 const el=(tag,cls='',txt='')=>{const x=document.createElement(tag);x.className=cls;x.textContent=txt;return x};
 const text=x=>x?.textContent.trim()||'', title=x=>text(one(x,':scope > summary'));
 const section=()=>el('section','sp-section'),help=s=>el('p','sp-help-text',s);
 function button(label,fn,cls='sp-btn'){
   const b=el('button','unique '+cls,label);b.type='button';b.addEventListener('click',fn);return b;
 }
 function flatten(node){
   for(const d of many(node,'details').reverse()){
     const part=section(),h=one(d,':scope > summary');
     if(h){part.append(el('h3','sp-section__title',text(h)));h.remove()}
     part.append(...d.childNodes);d.replaceWith(part);
   }
   return node;
 }
 function block(name,body){
   const panel=el('section','sp-card sp-seo-info');
   panel.append(el('h3','sp-section__title',name),flatten(body));return panel;
 }
 const card=()=>el('div','sp-card sp-card--flush sp-list');
 function row(name,info,tag,fn){
   const b=button('',fn,'sp-row'),main=el('span','sp-row__main');
   if(tag)main.append(el('span','sp-chip',tag));
   main.append(el('span','sp-row__title',name));
   if(info)main.append(el('span','sp-row__text',info));
   b.append(main);return b;
 }
 function entry(node,key=''){return {node,key:(text(node)+' '+key).toLowerCase()}}
 function inspect(d,name,info,tag){
   const body=section();one(d,':scope > summary')?.remove();body.append(...d.childNodes);
   return {name,info,tag,body,key:[name,info,tag,text(body)].join(' ').toLowerCase()};
 }
 function listPanel(entries,hint){
   const p=section(),list=card(),tools=el('div','sp-toolbar'),search=el('input','sp-input'),status=help('');
   const detail=section(),grid=el('div','sp-seo-grid'),mobile=el('select','sp-select sp-seo-choice');
   const split=!!entries[0]?.body;
   mobile.setAttribute('aria-label','Choose result');
   search.type='search';search.placeholder=hint;search.setAttribute('aria-label',hint);
   const prev=button('Previous',()=>{offset-=20;draw()}),next=button('Next',()=>{offset+=20;draw()});
   let offset=0,current=null,visible=[];
   function choose(item){
     current=item;
     if(!split||!item){detail.replaceChildren();return}
     for(const e of visible)e.node.setAttribute('aria-pressed',String(e===item));
     mobile.selectedIndex=visible.indexOf(item);
     detail.replaceChildren(block(item.name,typeof item.body==='function'?item.body():item.body));
   }
   mobile.onchange=()=>choose(visible[mobile.selectedIndex]);
   if(split)for(const e of entries)e.node=row(e.name,e.info,e.tag,()=>choose(e));
   function draw(){
     const q=search.value.trim().toLowerCase(),found=entries.filter(a=>a.key.includes(q));
     visible=found.slice(offset,offset+20);
     list.replaceChildren(...visible.map(a=>a.node));
     if(split){
       mobile.replaceChildren(...visible.map(e=>new Option(e.name)));
       choose(visible.includes(current)?current:visible[0]);
       grid.hidden=!visible.length;
     }
     list.hidden=!found.length;prev.disabled=!offset;next.disabled=offset+20>=found.length;
     prev.hidden=next.hidden=found.length<=20;
     status.textContent=found.length?(found.length>20?(offset+1)+'–'+Math.min(offset+20,found.length)+' of '+found.length:''):'No matching results.';
     tools.hidden=!status.textContent;
   }
   search.oninput=()=>{offset=0;draw()};
   tools.append(status,prev,next);p.append(search,tools);
   if(split){grid.append(list,mobile,detail);p.append(grid)}else p.append(list);
   draw();return p;
 }
 const picker=one(root,'.sp-fleet-research'),label=one(picker,'label'),select=one(label,'select');
 const sites=many(root,'[data-bp-site]'),selected=select?.value||(!select&&sites.length===1?sites[0].dataset.bpSite:'');
 const source=sites.find(d=>d.dataset.bpSite===selected),rank=one(picker,'.bp2pr'),idx=one(picker,'.bp-index');
 const searchHost=one(root,':scope > .bp-search-data'),other=one(root,':scope > .bp-extra-data');
 const page=section(),nav=el('div','sp-tabs'),panels=[],extras=section();
 const actions=el('div','sp-toolbar');
 if(label)actions.append(label);
 const coverage=one(picker,':scope > details > ul');
 if(coverage)extras.append(block('Research status',coverage));
 if(actions.children.length)page.append(actions);
 function tab(name,p,count){
   const b=button(name,()=>show(p),'sp-tab');
   if(count)b.append(el('span','sp-count',String(count)));
   panels.push({b,p});nav.append(b);return b;
 }
 function show(panel){
   for(const {b,p} of panels){p.hidden=panel!==p;b.classList.toggle('is-active',!p.hidden);b.setAttribute('aria-pressed',String(!p.hidden))}
 }
 page.append(nav);
 if(selected){
   const work=section(),tasks=many(source,'.bp-task'),period=one(source,':scope > p');
   if(period)work.append(help(text(period)));
   if(rank&&one(rank,'.tiles')){
     const stats=one(rank,'.tiles').cloneNode(true);
     many(stats,'.sp-stat').forEach((stat,i)=>{
       const filter=[0,7,8,2,9,10][i];
       const go=button('',()=>{
         const input=one(rank,'input'),select=one(rank,'select');
         input.value='';select.selectedIndex=filter;show(rank);select.dispatchEvent(new Event('input'));
       },'sp-stat');
       go.append(...stat.childNodes);go.title='View matching pages';stat.replaceWith(go);
     });
     work.append(stats);
   }
   const jobs=tasks.map(d=>{
     const name=title(d).replace(/^\d+\.\s*/,''),step=text(one(d,'strong')),info=text(one(d,'p'));
     return inspect(d,name,"",step);
   });
   if(jobs.length)work.append(listPanel(jobs,'Search recommendations by service, city or URL'));
   else work.append(help(source?'No qualified recommendations for the saved period. Review individual searches.':'No matching search report for this site.'));
   const record=one(picker,'[data-bp-decisions]');
   if(record){
     const plan=JSON.parse(record.textContent),board=section(),tools=el('div','sp-toolbar'),results=section();
     const tasks=plan.jobs;
     const summary=tasks.length+' findings across '+plan.pages+' pages reviewed · '+plan.excluded+' excluded from this plan · '+(plan.matched?plan.pairs:'Unavailable')+' eligible search pairs · through '+plan.end;
     board.append(el('h3','sp-section__title','SEO work plan'),help(summary));
     if(plan.inventory){
       const state=plan.matched?'Report dates match':!plan.searchDate?'Search report unavailable':plan.searchDate>plan.end?'Waiting for a newer page report':'Waiting for a newer search report';
       const status=el('strong','',state);
       status.setAttribute('role','status');
       board.append(status,help('Saved pages through '+plan.end+' | Searches through '+(plan.searchDate||'unavailable')+' | Pages scanned '+plan.scans+'/'+plan.inventory+' | Inspection results '+plan.inspections+'/'+plan.inventory));
       if(!plan.matched)board.append(help('Search recommendations are paused. A lower count does not mean issues were resolved. Check Research Management on the selected site for the current job stage.'));
       if(plan.scans<plan.inventory||plan.inspections<plan.inventory)board.append(help('Some results are missing. Counts may change with the next delivery.'));
     }
     if(plan.coverage)board.append(help(plan.coverage));
     if(!plan.matched){if(!plan.inventory)board.append(help('No matching search report for this period.'));}
     else if(plan.total===null)board.append(help('This report contains a limited search sample. Every eligible page was evaluated separately.'));
     else board.append(help(plan.saved+' of '+plan.total+' qualifying search pairs saved from the available sample. Only matching eligible pages are used.'));
     board.append(help('Awaiting data means an inspection is missing. Automatic compares the next dated report. Approval required means a draft is ready for you. Approve a task to send it to Action Items. No website edits are made.'),tools,results);
     const savedNotice=help(plan.actionError||'');savedNotice.setAttribute('role','status');board.insertBefore(savedNotice,tools);
     function describe(job){
       const body=section(),lines=[plan.domain+' · '+job.name,job.step,'Report through '+plan.end];
       function line(label,value){
         if(!value)return;
         body.append(el('strong','',label),el('p','',value));lines.push(label+' — '+value);
       }
       line('What to do',job.action);
       if(job.checks?.length){
         body.append(el('strong','','Automatic checks'),...job.checks.map(help));
         lines.push(...job.checks);
       }
       line('Page to review',job.from||job.path);
       if(job.from&&job.from!==job.path)line('Intended destination',job.path);
       line('What happened',job.why);
       if(job.query)line('Example search',job.query);
       line('Evidence and uncertainty',job.confidence);
       let draft;
       if(job.draft){
         const field=el('label','sp-field','Proposed wording · temporary draft');
         draft=el('textarea','sp-textarea');draft.rows=3;draft.value=job.edited??job.draft;
         draft.oninput=()=>job.edited=draft.value;field.append(draft);body.append(field);
       }
       line('How to check the result',job.measure);
       if(job.tracking){
         const r=job.tracking;
         body.prepend(help('Action Item #'+r.id+' · '+r.owner+(r.done?' · Completed ':' · Due ')+(r.date||'date unavailable')));
       }
       if(plan.actions&&job.ref&&!job.tracking){
         const config=plan.actions,fields=section(),options=el('div','sp-toolbar'),notice=help('');
         notice.setAttribute('role','status');
         function field(title,input){
           const label=el('label','sp-field',title);label.append(input);options.append(label);return input;
         }
         const owner=field('Assign to',el('select','sp-select'));
         for(const [id,name] of Object.entries(config.owners))owner.add(new Option(name,id,false,name==='Me'));
         const priority=field('Priority',el('select','sp-select'));
         for(const v of ['high','medium','low'])priority.add(new Option(v[0].toUpperCase()+v.slice(1),v,false,v==='medium'));
         const due=field('Due date (optional)',el('input','sp-input'));due.type='date';
         const approve=button('Approve and create Action Item',async()=>{
           if(job.saving||job.tracking||!due.reportValidity())return;
           const who=owner.selectedOptions[0].text;
           if(!confirm('Create an SEO Action Item for '+plan.domain+'?\n'+job.step+'\nAssigned to '+who+(who==='Me'?'':' (will be notified)')+'\nNo website edits will be made.'))return;
           job.saving=true;approve.disabled=true;notice.textContent='Saving…';
           try{
             const payload=new URLSearchParams({action:'bp2_approve_action',token:config.token,nonce:config.nonce,ref:job.ref,owner:owner.value,priority:priority.value,due:due.value,draft:draft?.value||''});
             const result=await (await fetch(config.url,{method:'POST',body:payload})).json();
             if(!result.success){notice.textContent=typeof result.data==='string'?result.data:'Refresh the Work plan to verify the task.';return}
             const r=result.data;
             job.tracking=r;job.bucket=r.done?'Completed':'In progress';
             const msg=(r.existing?'Already linked to':'Created')+' Action Item #'+r.id+' · '+r.owner+(r.done?' · Completed ':' · Due ')+(r.date||'');
             fields.replaceChildren(help(msg));
             savedNotice.textContent=msg+'. Refresh to update Fleet counts.';
             if(draft)draft.readOnly=true;
             for(const [key,x] of groups)x.textContent=key+' ('+tasks.filter(t=>inGroup(t,key)).length+')';
             const badge=one(workButton,'.sp-count');
             if(badge)badge.textContent=String(tasks.filter(t=>inGroup(t,'Needs attention')).length);
           }catch{notice.textContent='Could not confirm the save. Reload to check Action Items.'}
           finally{job.saving=false;approve.disabled=false}
         },'sp-btn sp-btn--primary');
         fields.append(el('strong','','Create an SEO task'),options,help('Leave the date blank for 3 days at high priority, 7 at medium or 14 at low. Approval saves the task and draft only.'),approve,notice);
         body.append(fields);
       }
       if(job.tracking&&draft)draft.readOnly=true;
       if(['Approval required','Manual intervention'].includes(job.bucket)){
         const status=help(''),toolbar=el('div','sp-toolbar');status.setAttribute('role','status');
         const copy=button('Copy task',async()=>{
           const value=lines.concat(draft?['Draft — '+draft.value]:[]).join('\n');
           try{await navigator.clipboard.writeText(value);status.textContent='Copied. Paste into Action Items when ready.'}
           catch{const box=el('textarea','sp-textarea');box.rows=7;box.value=value;box.readOnly=true;box.setAttribute('aria-label','Task text');status.replaceChildren(box);box.select()}
         },'sp-btn sp-btn--primary');
         toolbar.append(copy);body.append(toolbar,status);
       }
       if(job.facts.length)body.append(el('strong','','Saved evidence'),...job.facts.map(help));
       if(job.pairs.length){
         body.append(el('strong','','Searches for this page'));
         for(const [query,,metrics,prev,other] of job.pairs){
           const format=m=>m[0]+' clicks from '+m[1]+' impressions, average position '+m[2];
           body.append(help(query+' · '+format(metrics)+(prev?' · Previously '+format(prev):' · Previous result unknown')+(other?' · Also seen on '+other:'')));
         }
       }
       return body;
     }
     function entry(job){return {body:()=>describe(job),name:job.name,tag:job.bucket,info:job.step,key:[job.name,job.step,job.path,job.from,job.action,job.query,...job.pairs.map(x=>x[0])].join(' ').toLowerCase()};
     }
     const groups=new Map();
     const inGroup=(t,label)=>label==='All'||(label==='Needs attention'?['Approval required','Manual intervention'].includes(t.bucket):t.bucket===label);
     for(const label of ['Needs attention','Approval required','Manual intervention','In progress','Completed','Awaiting data','Automatic','Monitor','All']){
       const b=button(label+' ('+tasks.filter(t=>inGroup(t,label)).length+')',()=>{
         const matches=tasks.filter(t=>inGroup(t,label));
         for(const [key,x] of groups){x.classList.toggle('sp-btn--primary',key===label);x.setAttribute('aria-pressed',String(key===label))}
         results.replaceChildren(matches.length?listPanel(matches.map(entry),'Find a page, service, city or search'):help('No items in this category.'));
       });
       groups.set(label,b);tools.append(b);
     }
     const url=new URL(location.href),requested=url.searchParams.get('bp2bucket');
     if(groups.has(requested)){
       groups.get(requested).click();url.searchParams.delete('bp2bucket');history.replaceState(null,'',url);
     }else groups.get(tasks.some(t=>inGroup(t,'Needs attention'))?'Needs attention':'All').click();
     const workButton=tab('Work plan',board,tasks.filter(t=>inGroup(t,'Needs attention')).length);
   }

   tab('Overview',work,jobs.length);
   if(rank){
     const note=one(picker,':scope > p');if(note)rank.append(note);
     tab('Rankings',rank);
     // Page trends and inspection results are rendered directly in the rankings list.
   }else if(picker)work.append(help(text(one(picker,'p'))||'No current signed page report.'));
   if(idx){
     const issues=section(),items=many(idx,'.sp-group'),verify=many(idx,'article'),archive=many(idx,'li');
     const entries=items.map(d=>{
       const [path,...why]=title(d).split(' — ');return inspect(d,path,why.join(' — '),'Indexing');
     });
     const views=[],tools=el('div','sp-toolbar');
     function group(name,rows){
       const view=rows.length?listPanel(rows,'Search '+name.toLowerCase()):help('No '+name.toLowerCase()+' in the saved report.');
       const b=button(name+' ('+rows.length+')',()=>{for(const [btn,v] of views){v.hidden=v!==view;btn.classList.toggle('sp-btn--primary',!v.hidden);btn.setAttribute('aria-pressed',String(!v.hidden))}});
       tools.append(b);views.push([b,view]);
     }
     group('Issues',entries);
     if(verify.length)group('Link checks',verify.map(d=>inspect(d,text(one(d,'strong')),text(one(d,'p')),'')));
     if(archive.length)group('Service archives',archive.map(li=>{
       const [url,...parts]=text(li).split(' - ');const note=parts.join(' - ');
       return {name:url,info:note.slice(0,110),tag:'',body:help(note),key:text(li).toLowerCase()};
     }));
     issues.append(tools,help('Confirm the intended indexing and service coverage before making changes.'),...views.map(v=>v[1]));views[0][0].click();
     tab('Indexing',issues,items.length);
   }
   if(source){
     const queries=section(),articles=many(source,':scope > article');
     const queryRows=articles.map(a=>inspect(a,text(one(a,'h4')),text(one(a,'p')),''));
     if(period)queries.append(help(text(period)));
     const status=title(source);if(status)queries.append(help(status));
     if(queryRows.length)queries.append(listPanel(queryRows,'Search queries and pages'));
     else queries.append(help(text(one(source,':scope > p:last-child'))||'No saved searches.'));
     tab('Searches',queries);
     const report=one(source,'.bp-report');
     if(report&&text(report)){
       report.classList.add('sp-card');one(report,'form')?.classList.add('sp-toolbar');
       many(report,'button').forEach((b,i)=>{b.classList.remove('sp-link');b.classList.add('sp-btn');if(!i)b.classList.add('sp-btn--primary')});
       const reports=section();reports.append(help('Select the recommendations and edit the client wording in the preview. Agency notes stay private.'),report);
       tab('Client reports',reports);
     }
   }
 }else{
   const home=section();
   if(select){
     const choices=Array.from(select.options).filter(o=>o.value).map(o=>{
       const site=sites.find(d=>d.dataset.bpSite===o.value);
       return entry(row(o.textContent,site?title(site).slice(o.textContent.length).replace(/^\s*·\s*/,''):'View saved page report','',()=>{
         select.value=o.value;select.dispatchEvent(new Event('change'));
       }));
     });
     home.append(listPanel(choices,'Find a website'));
   }else home.append(flatten(searchHost));
   tab('Websites',home);
 }
 if(searchHost&&select){
   const search=one(searchHost,':scope > details:not(.sp-fleet-research)');
   const guide=one(search,':scope > details:not([data-bp-site])'),intro=one(search,':scope > p');
   if(guide||intro){const notes=section();if(intro)notes.append(intro);if(guide)notes.append(guide);
     extras.append(block('Search criteria',notes))}
 }
 if(other){
   const last=one(other,':scope > details:last-child');
   const rows=many(last,':scope > details').map(d=>({name:title(d),d}));
   if(rows.length){
     const history=section(),picker=el('select','sp-select'),field=el('label','sp-field','Website history'),report=section();
     for(const x of rows)picker.add(new Option(x.name));
     const domain=text(select?.selectedOptions[0]).toLowerCase();
     const index=domain&&selected?rows.findIndex(x=>x.name.split(/\s+/)[0].toLowerCase()===domain):-1;
     if(index>=0)picker.selectedIndex=index;
     else{picker.prepend(new Option('Choose a website',''));picker.selectedIndex=0}
     function render(){
       const record=rows[picker.selectedIndex-(index<0?1:0)];
       report.replaceChildren();
       if(!record)return;
       if(!record.view){
         const {d}=record;one(d,'summary')?.remove();flatten(d);
         const view=section();let group,baseline=false;
         for(const child of Array.from(d.children)){
           if(!group||child.matches('h2,h3,section')){
             group=el('section','sp-card');view.append(group);
           }
           if(child.matches('h2,h3')){
             const caption=text(child);
             if(/^Historical baseline/i.test(caption))baseline=true;
             group.append(el('h3','sp-section__title',/^How you.re doing/i.test(caption)?(baseline?'Historical comparison':'Latest 28 days'):caption));
           }else if(child.matches('dl')){
             const stats=el('div','sp-fleet-metrics');
             for(const dt of many(child,'dt')){
               const metric=el('div','sp-fleet-metric');
               metric.append(help(text(dt)),el('b','sp-stat__value',text(dt.nextElementSibling)));stats.append(metric);
             }
             group.append(stats);
           }else if(child.matches('table')){
             const wrap=el('div','sp-table-wrap');wrap.append(child);group.append(wrap);
           }else group.append(child);
         }
         record.view=view;
       }
       report.append(record.view);
     }
     picker.onchange=render;field.append(picker);
     if(index>=0)history.append(help(rows[index].name));
     else if(!selected)history.append(field);
     else history.append(help('No history for the selected website.'));
     history.append(report);render();
     tab('Fleet history',history);last.remove();
   }
   if(text(other))extras.append(flatten(other));
 }
 const controls=one(root,'.bp2-controls');
 if(controls){
   const rows=many(controls,'tbody tr'),filter=one(controls,'input[type=search]'),all=one(controls,'[data-all]');
   const actions=many(controls,'button[data-op]'),status=one(controls,'[role=status]');
   const visible=()=>rows.filter(r=>!r.hidden).map(r=>one(r,'input')).filter(i=>!i.disabled);
   const picked=()=>visible().filter(i=>i.checked);
   let busy=false;
   function refresh(){
     const n=picked().length,total=visible().length;
     all.checked=total>0&&n===total;all.indeterminate=n>0&&n<total;
     all.disabled=busy||!total;
     actions.forEach(b=>b.disabled=busy||!n);
     status.textContent=n+' selected of '+total+' available';
   }
   filter.oninput=()=>{
     for(const r of rows){
       r.hidden=!text(r).toLowerCase().includes(filter.value.trim().toLowerCase());
       if(r.hidden)one(r,'input').checked=false;
     }
     refresh();
   };
   controls.onchange=e=>{
     if(e.target===all)visible().forEach(i=>i.checked=all.checked);
     refresh();
   };
   for(const b of actions)b.onclick=async()=>{
     const list=picked();
     if(!list.length||busy||!confirm(b.textContent+' for '+list.length+' site(s)? Changes take effect after Fleet sync.'))return;
     busy=true;refresh();filter.disabled=true;status.textContent='Saving…';
     const data=new URLSearchParams({action:'bp2_manage_research',nonce:controls.dataset.nonce,op:b.dataset.op});
     list.forEach(i=>data.append('sites[]',i.value));
     let note;
     try{
       const result=await (await fetch(controls.dataset.url,{method:'POST',body:data})).json();
       if(!result.success||!Array.isArray(result.data.saved))throw Error();
       const saved=new Set(result.data.saved);
       for(const i of list)if(saved.has(i.value)){
         one(i.closest('tr'),'[data-state]').textContent=({enable:'Enabled',pause:'Paused',run:'Run queued'})[b.dataset.op]+' · awaiting sync';
         i.checked=false;
       }
       note=saved.size+' saved. '+result.data.skipped+' skipped. Refresh after sync to verify. Sites with an outstanding run are skipped.';
     }catch{note='Could not confirm settings. Reload to check before retrying.'}
     busy=false;filter.disabled=false;refresh();status.textContent=note;
   };
   refresh();extras.prepend(controls);
 }
 if(extras.children.length)tab('Research',extras);
 const network=one(root,'[data-bp-network]');
 if(network){
   const sites=JSON.parse(network.textContent),panel=section(),filters=el('div','sp-toolbar'),results=section();
   const buckets=['Approval required','Manual intervention','In progress','Completed','Awaiting data','Automatic','Monitor'];
   const checks=s=>s.state.startsWith('Check ');
   const count=(s,k)=>s.plan?.groups[k]?.count||0;
   const linked=sites.flatMap(s=>s.linked||[]);
   const choices=[
     ['Open tasks',s=>s.linked?.some(t=>!t.done)],
     ['Completed tasks',s=>s.linked?.some(t=>t.done)],
     ['Needs attention',s=>checks(s)||(!s.paused&&(count(s,buckets[0])+count(s,buckets[1])>0))],
     ['Research issues',checks],
     ['Waiting',s=>['Awaiting sync','Queued','Scanning','Awaiting report','Partial report'].includes(s.state)],
     ['Not reporting',s=>['No check-in','Inactive','Paused','Work plan unavailable'].includes(s.state)],
     ...buckets.map(k=>[k,s=>!s.paused&&count(s,k)>0]),
     ['All sites',()=>true]
   ];
   const priority=(s,k)=>k||(s.paused||checks(s)?'':buckets.find(b=>count(s,b)));
   const score=(s,k)=>checks(s)&&!k?100000:(s.plan?.groups[priority(s,k)]?.score||0);
   panel.append(el('h3','sp-section__title','Fleet SEO command center'),
     help(linked.filter(t=>!t.done).length+' open SEO tasks · '+linked.filter(t=>t.done).length+' completed · Latest task per finding'),
     help(sites.length+' eligible sites · '+sites.filter(s=>s.on).length+' last reported active · '+sites.filter(s=>s.state==='Reporting').length+' reporting · '+sites.filter(checks).length+' research issues'),
     help('Filters count sites. A site can appear in several groups. In progress and Completed reflect linked Action Items on current findings. Automatic means a follow-up check.'),filters,results);
   const research=s=>{
     const b=panels.find(x=>x.p===extras);
     if(!b)return;
     b.b.click();
     const search=one(controls,'input[type=search]');
     search.value=s.site;search.dispatchEvent(new Event('input'));search.focus();
   };
   function detail(s,k){
     const body=section(),plan=s.plan,tools=el('div','sp-toolbar');
     const open=label=>{
       const u=new URL(location.href);
       u.searchParams.set('sp_panel','fleet-seo');u.searchParams.set('bp2pages',s.hash);
       u.searchParams.set('bp2bucket',label||'All');location.assign(u);
     };
     body.append(el('strong','',s.state),help('Last research sync '+s.last+' · Next '+(s.paused?'paused':s.next)+' · UTC'));
     if(s.linked?.length){
       body.append(el('strong','','Linked Action Items'));
       for(const task of s.linked)body.append(help('#'+task.id+(task.done?' · Completed ':' · Due ')+(task.date||'date unavailable')));
     }
     if(s.issue)body.append(help(s.issue));
     if(s.inspections&&s.inspections!==s.issue)body.append(help('Inspections · '+s.inspections));
     const guidance={
       'Check sync':'Check the last Fleet connection and framework version before queuing another run.',
       'Check research':'Check the reported issue under Research. After correcting it, select the site and use Enable and queue.',
       'Check inspections':'Review the latest inspection results before restarting research.',
       'No check-in':'Confirm the framework update and nightly Fleet connection.',
       'Inactive':'Use Enable and queue under Research to schedule the first scan.',
       'Awaiting sync':'Wait for the next nightly connection before sending another request.',
       'Scanning':'The site is collecting data. Saved findings may change as batches arrive.',
       'Queued':'A scan has been requested. Check the next scheduled time under Research.',
       'Partial report':'Review the available evidence and wait for missing data before approving changes.'
     };
     if(guidance[s.state])body.append(help(guidance[s.state]));
     if(!plan&&!guidance[s.state])body.append(help('No current Work plan available. Check the framework version, pairing and next run under Research.'));
     if(plan){
       body.append(help('Saved report through '+plan.end+' · '+plan.pages+' pages reviewed · '+plan.scans+' of '+plan.inventory+' scanned'));
       if(!plan.matched)body.append(help('No matching search sample. Page findings are still available.'));
       if(s.paused)body.append(help('Research paused. These are saved findings.'));
       const group=plan.groups[priority(s,k)];
       if(group){
         body.append(el('strong','',group.name+' · '+group.step),el('p','',group.action));
         tools.append(button('Open work plan',()=>open(priority(s,k)),'sp-btn sp-btn--primary'));
       }else tools.append(button('Open work plan',()=>open('All')));
       const links=el('div','sp-toolbar');
       for(const label of buckets)if(count(s,label))links.append(button(label+' ('+count(s,label)+')',()=>open(label)));
       body.append(links);
     }
     body.append(tools);tools.append(button('Manage research',()=>research(s)));
     return body;
   }
   let initial;
   for(const [label,match] of choices){
     const group=buckets.includes(label)?label:'';
     const items=sites.filter(match).sort((a,b)=>score(b,group)-score(a,group)||a.site.localeCompare(b.site));
     const b=button(label+' ('+items.length+')',()=>{
       for(const x of filters.children){x.setAttribute('aria-pressed',String(x===b));x.classList.toggle('sp-btn--primary',x===b)}
       const entries=items.map(s=>{
         const k=priority(s,group),job=s.plan?.groups[k];
         return {name:s.site,tag:group||s.state,info:job?job.name+' · '+job.step+(job.count>1?' (+'+(job.count-1)+')':''):s.issue||s.state,
            key:[s.site,s.state,s.issue,job?.name,job?.step].join(' ').toLowerCase(),body:()=>detail(s,group)};
       });
       results.replaceChildren(entries.length?listPanel(entries,'Find a site or highlighted task'):help('No sites in this group.'));
     });
     filters.append(b);
     if(label==='Needs attention'&&items.length||label==='All sites'&&!initial)initial=b;
   }
   initial.click();
   const networkButton=tab('Command center',panel);
   nav.prepend(networkButton);
   if(!selected)panels.unshift(panels.pop());
 }
 if(!panels.length)return;
 for(const {p} of panels)page.append(p);
 show(panels[0].p);root.replaceChildren(page);
})();

