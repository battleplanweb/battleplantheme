(() => {
  const panel = document.getElementById('sp-panel-fleet-gbp');
  const root = panel?.querySelector('[data-fleet-review]');
  if (!root || root.dataset.bound) return;
  root.dataset.bound = '1';
  let picker=panel.querySelector('[data-gbp-client]');
  let client='';
  const status = panel.querySelector('[data-review-status]');
  const reload = panel.querySelector('[data-review-refresh]');
  let busy = false, dirty = false, loaded = false, timer;
  const admin=document.getElementById('sp-panel-admin-gbp');
  const host=admin?.querySelector('[data-gbp-settings-host]');
  const shell=root.parentElement, home=shell.parentElement;
  const anchor=document.createComment('GBP review');
  shell.before(anchor);
  const inSettings=()=>!!host && admin.classList.contains('active');
  const active=()=>panel.classList.contains('active') || inSettings();
  const config=new Set(['settings','location','recovery']);
  let syncView=()=>{}, lastWork='services', lastSettings='settings';
  const exportPanel = panel.querySelector('#sp-gbp-export');
  if(exportPanel) {
    const title=exportPanel.querySelector('h3');
    if(title) title.className='sp-section__title';
  }
  const state = {tab:'services',filter:'',search:'',id:null};
  function setup() {
    const one = s => root.querySelector(s), all = s => [...root.querySelectorAll(s)];
    const master=one('[data-enroll-all]');
    if (master) {
      const items=all('[data-enroll-item]');
      const approval=one('[name=fleet_ok]');
      const sync=()=>{
        const n=items.filter(el=>el.checked).length;
        master.checked=n===items.length;
        master.indeterminate=n>0 && n<items.length;
        one('[data-enroll-count]').textContent=n+' of '+items.length+' selected';
        approval.required=n>0;
        approval.checked=false;
      };
      master.onchange=()=>{
        items.forEach(el=>{el.checked=master.checked;});
        sync();
        items[0].dispatchEvent(new Event('input',{bubbles:true}));
      };
      items.forEach(el=>{el.onchange=sync;});
      sync();
    }
    const tabs=all('[data-view]');
    function switchTo(key) {
      state.tab = key;
      if(config.has(key)) lastSettings=key; else lastWork=key;
      tabs.forEach(b=>{
        b.classList.toggle('is-active',b.dataset.view===key);
        b.setAttribute('aria-pressed',String(b.dataset.view===key));
      });
      all('[data-pane]').forEach(p=>p.hidden=p.dataset.pane!==key);
      if (exportPanel) exportPanel.hidden=key!=='export';
    }
    tabs.forEach(b=>{
      if(b.dataset.view==='export' && (!exportPanel || client)) b.remove();
      b.onclick=()=>switchTo(b.dataset.view);
    });
    all('[data-scan-open]').forEach(b=>b.onclick=()=>{
      if(!picker || busy) return;
      if(picker.value===b.dataset.scanOpen){switchTo('services');return;}
      if([...picker.options].some(o=>o.value===b.dataset.scanOpen)){
        picker.value=b.dataset.scanOpen;picker.onchange();
      }else status.textContent='Reload Site Fleet to update the business list.';
    });
    syncView=()=>{
      tabs.forEach(b=>{
        b.hidden=!!host && config.has(b.dataset.view)!==inSettings();
      });
      switchTo(host ? (inSettings()?lastSettings:lastWork) : state.tab);
    };
    syncView();
    const filter=one('[data-filter]');

    const rows=all('[data-service]'), search=one('[data-search]');
    const list=one('[data-services]'), dialog=one('[data-review-dialog]');
    const editors=all('[data-editor]'), publish=one('[value=send_ready]');
    const name=r=>r.querySelector('.sp-row__title').textContent;
    let visible=[], index=0, layout='1';
    // Site Pulse's segmented control is scoped to its main script.
    function spColsToggleHTML(key, twoTitle) {
	const svg = (inner) => `<svg class="sp-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${inner}</svg>`;
	return `<div class="sp-seg sp-seg--end" role="group" aria-label="Layout" data-sp-cols="${key}">`
		+ `<button type="button" class="unique sp-seg__btn" data-n="1" title="One column" aria-label="One column">${svg('<rect x="5" y="4" width="14" height="16" rx="2"/>')}</button>`
		+ `<button type="button" class="unique sp-seg__btn" data-n="2" title="${'Two columns'}" aria-label="Two columns">${svg('<rect x="3" y="4" width="7.5" height="16" rx="2"/><rect x="13.5" y="4" width="7.5" height="16" rx="2"/>')}</button>`
		+ `<button type="button" class="unique sp-seg__btn" data-n="cards" title="Cards" aria-label="Cards">${svg('<rect x="3" y="3" width="7.5" height="7.5" rx="1.5"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="1.5"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="1.5"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="1.5"/>')}</button>`
		+ '</div>';
}

    const key='sp-fleet-gbp-layout';
    try { layout=localStorage.getItem(key)||'1'; } catch {}
    if (!['1','2','cards'].includes(layout)) layout='1';
    const lists=all('[data-pane] .sp-list').filter(el=>el!==list);
    lists.forEach(el=>{
      const card=el.parentElement.classList.contains('sp-card--flush')?el.parentElement:document.createElement('div');
      if(!card.parentNode){
        card.className='sp-card sp-card--flush';
        el.before(card);card.append(el);
      }
      if(!card.parentElement.hasAttribute('data-sp-cols-list')){
        const wrap=document.createElement('div');
        wrap.setAttribute('data-sp-cols-list','');
        card.before(wrap);wrap.append(card);
      }
    });
    all('[data-pane]').forEach(p=>{
      if(!p.querySelector('.sp-list')) return;
      const h=p.querySelector('.sp-section__title');
      if(!h)return;
      let bar=h.closest('.sp-section__head');
      if(!bar){
        bar=document.createElement('div');
        bar.className='sp-section__head';
        h.before(bar);bar.append(h);
      }
      bar.insertAdjacentHTML('beforeend',spColsToggleHTML('fleet-gbp-'+p.dataset.pane));
    });
    function splitList(el,items){
      const half=Math.ceil(items.length/2);
      const split=layout==='2' && items.length>1 && matchMedia('(min-width:1280px)').matches;
      el.classList.toggle('is-split',split);
      el.style.setProperty('--sp-rows',half);
      items.forEach((r,i)=>{
        r.classList.toggle('is-col-top',split && (i===0||i===half));
        r.classList.toggle('is-col-end',split && (i===half-1||i===items.length-1));
      });
    }
    const choices=all('[data-sp-cols] .sp-seg__btn');
    function arrange(){
      [panel,admin].filter(Boolean).forEach(parent=>{
        parent.classList.toggle('is-2col',layout==='2');
        parent.classList.toggle('is-cards',layout==='cards');
      });
      choices.forEach(b=>{
        b.classList.toggle('is-active',b.dataset.n===layout);
        b.setAttribute('aria-pressed',String(b.dataset.n===layout));
      });
      if(list) splitList(list,visible);
      lists.forEach(el=>splitList(el,[...el.children]));
    }
    choices.forEach(b=>b.onclick=()=>{
      layout=b.dataset.n;
      try {localStorage.setItem(key,layout);} catch {}
      arrange();
    });
    arrange();
    if(!filter) return;
    function select(n){
      if(!visible[n]) return;
      index=n;
      const row=visible[n];
      editors.forEach(e=>e.hidden=e.dataset.editor!==row.dataset.service);
      one('[data-title]').textContent=name(row);
      one('[data-prev]').disabled=n===0;
      one('[data-next]').disabled=n===visible.length-1;
      one('[data-position]').textContent=(n+1)+' of '+visible.length;
      one('[data-save-all]').hidden=!one('[data-editor]:not([hidden]) textarea');
      if(!dialog.open) dialog.showModal();
      dialog.scrollTop=0;
    }
    all('[data-close]').forEach(b=>b.onclick=()=>dialog.close());
    dialog.addEventListener('close',()=>{
      if(dirty && !busy && dialog.isConnected) status.textContent='Unsaved edits. Save all edits before leaving.';
    });
    publish.form.addEventListener('submit',()=>{if(dialog.open) dialog.close();});
    function refresh(){
      state.filter=filter.value;state.search=search.value;
      const term=state.search.trim().toLowerCase();
      visible=rows.filter(r=>(filter.value==='All'||r.dataset.groupName===filter.value||(filter.value==='Blank'&&r.dataset.empty==='1')) && name(r).toLowerCase().includes(term));
      list.replaceChildren(...visible);
      list.parentElement.hidden=!visible.length;
      one('[data-none]').hidden=!!visible.length;
      arrange();
    }
    function count(){
      let total=0;
      editors.forEach(e=>{
        const d=e.querySelector('textarea'), c=e.querySelector('input[name^="exclude"]');
        if(!c || !d) return;
        const included=!c.checked && d.value.trim()===d.defaultValue.trim();
        if(included && d.value.trim()) total++;
      });
      publish.disabled=!total;
      publish.textContent=total?'Publish '+total+' to Google':'Publish to Google';
      one('[data-selection]').textContent=total?'Includes selections across all filters.':'Save to approve edits before publishing.';
    }
    editors.forEach(editor=>{
      const button=editor.querySelector('[data-rewrite]');
      if(!button) return;
      const field=editor.querySelector('textarea'), msg=editor.querySelector('[data-rewrite-msg]');
      const box=editor.querySelector('[data-suggestion]'), copy=box.querySelector('p');
      let version=0, task;
      function reset(){
        version++;
        task?.abort();
        box.hidden=true;
        msg.textContent='';
        button.disabled=false;
        button.textContent=field.value.trim()?'AI rewrite':'Generate draft';
      }
      field.addEventListener('input',reset);
      box.querySelector('[data-discard]').onclick=reset;
      box.querySelector('[data-use]').onclick=()=>{
        field.value=copy.textContent;
        field.dispatchEvent(new Event('input',{bubbles:true}));
        msg.textContent='Draft updated. Save to approve this wording.';
        field.focus();
      };
      reset();
      button.onclick=async()=>{
        reset();
        const id=version, data=new FormData();
        data.set('fleet_client',client);
        data.set('action','bp2_fleet_rewrite');
        data.set('fleet_nonce',root.dataset.nonce);
        data.set('revision',field.form.elements.namedItem('revision').value);
        data.set('slot',editor.dataset.editor);
        data.set('wording',field.value);
        button.disabled=true;
        msg.textContent='Writing a suggestion…';
        const controller=task=new AbortController();
        const timeout=setTimeout(()=>controller.abort(),55000);
        try {
          const res=await fetch(root.dataset.url,{method:'POST',credentials:'same-origin',body:data,cache:'no-store',signal:controller.signal});
          if(id!==version || !editor.isConnected) return;
          if(res.status===409 || res.status===403) {msg.textContent='Review or session changed. Copy unsaved edits before refreshing.';return;}
          if(res.status===422) {msg.textContent='No new wording passed the detail and repetition checks. Your text is unchanged.';return;}
          if(!res.ok) throw Error();
          const result=await res.json();
          if(id!==version || !editor.isConnected) return;
          if(!result.success || typeof result.data?.draft!=='string' || !result.data.draft.trim()) throw Error();
          copy.textContent=result.data.draft;
          box.hidden=false;
          msg.textContent='Review the suggestion before using it.';
          const note=box.querySelector('[data-copy-source]') || document.createElement('p');
          note.dataset.copySource='';
          note.className='sp-help-text';
          note.textContent=result.data.excerpt ? 'Related wording from '+result.data.basis+' — “'+result.data.excerpt+'”' : 'Based on '+(result.data.basis||'the existing text')+'. Check the facts against the website.';
          copy.after(note);
        } catch {
          if(id===version) msg.textContent='Could not generate a draft. Your text is unchanged.';
        } finally {
          clearTimeout(timeout);
          if(id===version) button.disabled=false;
        }
      };
    });

    all('[data-remove-service]').forEach(toggle=>{
      toggle.onchange=()=>{
        if(!toggle.checked) return;
        toggle.checked=false;
        const editor=toggle.closest('[data-editor]');
        if(busy || editor.hidden || !dialog.open) return;
        const otherEdits=editors.some(e=>e!==editor && [...e.querySelectorAll('textarea,input[name]')].some(el=>
          el.type==='checkbox'?el.checked!==el.defaultChecked:el.value!==el.defaultValue));
        if(otherEdits){
          editor.querySelector('[data-remove-msg]').textContent='Save your other service edits before removing this service.';
          return;
        }
        const data=new FormData();
        const form=toggle.form;
        for(const key of ['_wpnonce','revision']) data.set(key,form.elements.namedItem(key).value);
        data.set('queue_action','remove_service');
        data.set('remove_slot',editor.dataset.editor);
        data.set('remove_key',toggle.dataset.removeService);
        dialog.close();
        load(data);
      };
    });

    rows.forEach(r=>r.onclick=()=>select(visible.indexOf(r)));
    one('[data-prev]').onclick=()=>select(index-1);
    one('[data-next]').onclick=()=>select(index+1);
    all('[data-scope]').forEach(b=>b.onclick=()=>{filter.value=b.dataset.scope;search.value='';refresh();});
    filter.value=state.filter || (rows.some(r=>r.dataset.groupName==='Exceptions')?'Exceptions':'All');
    search.value=state.search;filter.onchange=refresh;search.oninput=refresh;
    publish.form.addEventListener('input',count);
    refresh();count();
  }
  if(exportPanel) exportPanel.hidden=true;
  matchMedia('(min-width:1280px)').addEventListener('change',()=>root.querySelector('[data-sp-cols] .is-active')?.click());

  async function load(data = new FormData()) {
    if (busy) return;
    clearTimeout(timer);
    busy = true;
    if(picker) picker.disabled=true;
    data.set('fleet_client',client);
    reload.disabled = true;
    root.inert = true;
    const writing = data.has('queue_action');
    status.textContent = data.get('queue_action')==='remove_service' ? 'Removing service and verifying Google inventory…' : writing ? 'Processing request…' : 'Loading saved review…';
    data.set('action', 'bp2_fleet_review');
    data.set('fleet_nonce', root.dataset.nonce);
    try {
      const res = await fetch(root.dataset.url, {method:'POST', credentials:'same-origin', body:data, cache:'no-store'});
      const result = await res.json();
      if (!res.ok || !result.success || (result.data.client??'')!==client || typeof result.data.html !== 'string') throw Error();
      const next = document.createElement('div');
      next.innerHTML = result.data.html;
      const problem = next.querySelector(':scope > [role=alert]');
      if (problem && dirty && data.get('queue_action')!=='remove_service') {
        status.textContent = problem.textContent;
        return;
      }
      if (result.data.picker) {
        let slot=shell.querySelector('[data-gbp-switcher]');
        if (!slot) {
          slot=document.createElement('div');
          slot.dataset.gbpSwitcher='';
          const header=reload.closest('.sp-section__head');
          const oldTitle=header?.querySelector('.sp-section__title');
          if (oldTitle?.textContent.trim()==='Lovejoy HVAC') oldTitle.remove();
          if (picker) (picker.closest('label') || picker).remove();
          if (header) header.prepend(slot); else root.before(slot);
        }
        slot.innerHTML=result.data.picker;
        picker=slot.querySelector('[data-gbp-client]');
        bindPicker();
        if (!picker || picker.value!==client) {
          root.replaceChildren();
          status.textContent='Location unavailable. Refresh Site Pulse to reload the business list.';
          return;
        }
      }
      root.replaceChildren(...next.childNodes);
      setup();
      loaded = true;
      dirty = false;
      status.textContent = data.get('queue_action')==='save' ? 'Review saved.' : '';
      if (result.data.running) timer = setTimeout(() => {
        if (active() && !dirty && !root.querySelector('dialog[open]')) load();
      }, 30000);
    } catch {
      status.textContent = writing ? 'Result unknown. Refresh the review before repeating any action.' : 'Unable to load the review. Refresh Site Pulse and try again.';
    } finally {
      root.inert = false;
      reload.disabled = false;
      busy = false;
      if(picker) picker.disabled=false;
    }
  }
  root.addEventListener('submit', e => {
    e.preventDefault();
    const button = e.submitter;
    if (!button || button.name !== 'queue_action' || busy) return;
    if (dirty && !['save','send_ready'].includes(button.value) && root.querySelector('textarea[data-edited]')) {
      status.textContent = 'Save your edits on the Services tab first.'; return;
    }
    if (dirty && !['rotation_save','save','send_ready'].includes(button.value) && !window.confirm('Discard unsaved changes and continue?')) return;
    if (button.value==='send_ready' && !window.confirm(button.textContent+' across all filters?')) return;
    if (['start','restart','fill'].includes(button.value)) lastWork=state.tab='services';
    const data = new FormData(e.target);
    if (button.value==='save') {
      const modalSave=button.hasAttribute('data-save-all');
      e.target.querySelectorAll('[data-editor]').forEach(editor=>{
        const field=editor.querySelector('textarea');
        if(!field || !field.value.trim() || editor.querySelector('input[name^="exclude"]:checked')) return;
        const changed=field.value.trim()!==field.defaultValue.trim();
        if(changed || (modalSave && !editor.hidden)) {
          data.set('include['+editor.dataset.editor+']','on');
        }
      });
    }
    data.set(button.name,button.value);
    load(data);
  });
  root.addEventListener('input', e => {
    if (!e.target.name) return;
    dirty = true;
    clearTimeout(timer);
    if (e.target.matches('textarea,[name^="exclude"]')) {
      const field = root.querySelector('textarea');
      if (field) field.dataset.edited = '1';
    }
  });
  reload.addEventListener('click', () => {
    if (!dirty || window.confirm('Discard unsaved changes and reload the saved review?')) load();
  });
  function bindPicker(){
    if(!picker) return;
    picker.value=client;
    picker.onchange=()=>{
      if(busy || (dirty && !window.confirm('Discard unsaved edits and switch business?'))){picker.value=client;return;}
      client=picker.value;
      lastWork='services';
      if(inSettings()) lastSettings='location';
      Object.assign(state,{tab:inSettings()?'location':'services',filter:'',search:'',id:null});
      root.replaceChildren();
      if(exportPanel) exportPanel.hidden=true;
      dirty=false;loaded=false;
      load();
    };
  }
  bindPicker();
  function visit() {
    if (!active()) { clearTimeout(timer); return; }
    if(host && inSettings() && shell.parentElement!==host) host.append(shell);
    if(host && !inSettings() && shell.parentElement!==home) anchor.after(shell);
    syncView();
    if (!dirty && !loaded) load();
  }
  let was='';
  const watch=new MutationObserver(()=>{
    const mode=inSettings()?'settings':active()?'work':'';
    if(was===mode)return;
    was=mode;visit();
    if(mode && loaded && !dirty && root.querySelector('[data-running]')) load();
  });
  [panel,admin].filter(Boolean).forEach(p=>watch.observe(p,{attributes:true,attributeFilter:['class']}));
  visit();
})();
