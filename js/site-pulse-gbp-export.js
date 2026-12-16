/* Site Pulse - agency GBP export. No external libraries or storage of search text in the browser cache. */
(() => {
	'use strict';
	const date = d => d.toISOString().slice(0, 10);
	const shift = (d, n) => date(new Date(Date.parse(d + 'T00:00:00Z') + n * 86400000));
	function days(a, b) {
		const result = [];
		for (let d = a; d <= b; d = shift(d, 1)) result.push(d);
		return result;
	}
	function plan(start, end, compare) {
		if (![start, end, compare].every(d => /^20\d\d-\d\d-\d\d$/.test(d)) || end < start || shift(compare,-55) < '2000-01-01')
			throw Error('Check dates (2000–2099).');
		const study = days(start, end), recent = days(shift(compare,-27), compare);
		const prior = days(shift(compare,-55), shift(compare,-28));
		const calendar = [...new Set([...study, ...recent, ...prior])].sort();
		const months = arr => [...new Set(arr.map(d => d.slice(0,7)))];
		return {study, recent, prior, calendar, months:months(study), tasks:[
			'verify', ...months(calendar).flatMap(m => ['core:'+m,'bookings:'+m]),
			...months(study).map(m => 'keywords:'+m), 'reviews'
		]};
	}
	function csv(values) {
		return values.map(value => {
			let s = String(value ?? '').replace(/[\x00-\x1f\x7f]/g,' ');
			if (/^[\s\u200b-\u200f\ufeff]*[=+\-@＝＋－＠]/u.test(s)) s = "'" + s;
			return '"' + s.replaceAll('"','""') + '"';
		}).join(',') + '\r\n';
	}

	// ZIP STORE, UTF-8. Construct locally after the final per-location permission check.
	function zip(files) {
		const enc = new TextEncoder(), body = [], directory = [];
		const table = Array.from({length:256}, (_, i) => {
			for (let j=0; j<8; j++) i = (i>>>1) ^ (i&1 ? 0xedb88320 : 0);
			return i;
		});
		const word = n => [n&255, n>>>8&255], long = n => [...word(n), ...word(n>>>16)];
		let offset = 0, size = 0;
		for (const [name, lines] of Object.entries(files)) {
			const path = enc.encode(name);
			let crc = -1, length = 0;
			const chunks = [];
			for (let i=0; i<lines.length; i+=4096) {
				const data = enc.encode(lines.slice(i,i+4096).join(''));
				for (const byte of data) crc = table[(crc^byte)&255] ^ (crc>>>8);
				length += data.length;
				chunks.push(data);
			}
			const fields = [20,0,0,8,0,0,0,0,33,0,...long(~crc),...long(length),...long(length),...word(path.length),0,0];
			const head = Uint8Array.of(80,75,3,4,...fields,...path);
			const entry = Uint8Array.of(80,75,1,2,20,0,...fields,0,0,0,0,0,0,0,0,0,0,...long(offset),...path);
			body.push(head,...chunks);
			directory.push(entry);
			size += entry.length;
			offset += head.length + length;
			if (offset+size >= 4294967295) throw Error('ZIP exceeds 4 GB. Split by business.');
		}
		const count = word(directory.length);
		return new Blob([...body,...directory,Uint8Array.of(80,75,5,6,0,0,0,0,...count,...count,...long(size),...long(offset),0,0)],{type:'application/zip'});
	}

	function report(job, metrics, results, skipped=[]) {
		const p = plan(...job.dates);
		const files = {};
		const exceptions = files['GBP-Unmatched.csv'] = [csv(['mapping','reason'])];
		for (const item of skipped) exceptions.push(csv([item.slice(0,item.lastIndexOf(' ')),item.split(' ').at(-1)]));
		const summary = 'metric interval start end observed_total days_returned expected_days completeness';
		const headers = {
			Locations:'business_name city state timezone mapping access',
			Daily:'metric date value observation_status freshness',
			Monthly:summary, Comparison:summary,
			Keywords:'month query count less_than status',
			Reviews:'period snapshot_date rating total_reviews created currently_replied status',
			Coverage:'request status detail',
			Acquisition:'through_date days new_reviews answered status',
			Availability:'metric first_usable last_usable expected_days observed_days missing_days'
		};
		for (const [name, fields] of Object.entries(headers))
			files['GBP-'+name+'.csv'] = [csv(('site_id domain location_id '+fields).split(' '))];
		let checks = 0, complete = 0, gaps = 0;
		for (const [row, tasks] of results) {
			const add = (name,...values) => files['GBP-'+name+'.csv'].push(csv([row.site,row.domain,'locations/'+row.id,...values]));
			const info = tasks.verify.pages[0] || {};
			const failed = tasks.verify.error;
			const today = new Intl.DateTimeFormat('sv-SE',{timeZone:row.zone}).format(new Date());
			const status = Object.values(tasks).some(t=>t.error) ? 'request_errors' : 'requests_ok';
			add('Locations',info.name,info.city,info.state,row.zone,failed || info.source || 'verified',failed || status);
			for (const [key,t] of Object.entries(tasks)) add('Coverage',key,t.error || 'ok',t.pages.length+' pages');
			if (failed || status==='request_errors') exceptions.push(csv([row.domain+' '+row.key,failed || 'see_coverage']));
			if (failed) { add('Coverage','all reports','skipped',failed); continue; }
			for (const metric of [...metrics,'BUSINESS_BOOKINGS']) {
				const points = new Map();
				for (const day of p.calendar) {
					const task = tasks[(metric === 'BUSINESS_BOOKINGS' ? 'bookings:' : 'core:')+day.slice(0,7)];
					const series = task.pages[0]?.series?.[metric];
					const [v,s] = series?.[day] || [null,task.error || (series ? 'missing_date' : 'metric_unavailable')];
					const freshness = day > shift(today,-3) ? 'incomplete_date' : 'historical';
					add('Daily',metric,day,v,s,freshness);
					points.set(day,{v,s,freshness});
				}
				const usable=p.study.filter(d=>points.get(d).v!=null && points.get(d).freshness==='historical');
				add('Availability',metric,usable[0],usable.at(-1),p.study.length,usable.length,p.study.length-usable.length);
				function interval(file,label,dates) {
					const vals = dates.map(d=>points.get(d));
					const known = vals.filter(x=>x.v != null);
					const total = known.length ? known.reduce((n,x)=>n+x.v,0) : null;
					const state = !known.length ? 'unavailable' : known.length !== dates.length ||
						vals.some(x=>x.freshness !== 'historical') ? 'partial' : 'complete';
					add(file,metric,label,dates[0],dates.at(-1),total,known.length,dates.length,state);
					if (state !== 'complete') {
						gaps++;
						add('Coverage',metric+' '+label,state,[...new Set(vals.map(x=>x.v == null ? x.s : x.freshness).filter(x=>x !== 'historical'))].join(' '));
					} else complete++;
					// Independent sum from normalized API pages over this exact interval.
					let raw = 0, count = 0;
					for (const [task,t] of Object.entries(tasks)) {
						if (!task.startsWith(metric === 'BUSINESS_BOOKINGS' ? 'bookings:' : 'core:')) continue;
						for (const [d,point] of Object.entries(t.pages[0]?.series?.[metric] || {})) {
							if (d >= dates[0] && d <= dates.at(-1) && d.startsWith(task.split(':')[1]) && point[0] != null) {
								raw += point[0]; count++;
							}
						}
					}
					if (raw !== (total ?? 0) || count !== known.length) throw Error('Reconciliation failed');
					if (count) checks++;
				}
				for (const m of p.months) interval('Monthly',m,p.study.filter(d=>d.startsWith(m)));
				interval('Comparison','prior',p.prior);
				interval('Comparison','recent',p.recent);
			}
			const reviews = tasks.reviews, seen = new Map();
			for (const page of reviews.pages) for (const [id,d,r] of page.items || []) seen.set(id,[d,r]);
			const snap = reviews.pages[0];
			const reviewState = reviews.error || (reviews.pages.some(x=>x.invalid) || snap?.count == null ||
				seen.size !== snap.count ? 'partial' : 'available');
			const through = shift(snap?.localDay || today,-1);
			for (const n of [30,90,180,365]) {
				const first = shift(through,1-n);
				const group = [...seen.values()].filter(([d])=>d>=first && d<=through);
				const full = reviewState==='available';
				add('Acquisition',through,n,full?group.length:null,full?group.filter(x=>x[1]).length:null,reviewState);
			}
			add('Reviews','current',(snap?.snapshot || reviews.stamp),snap?.rating,snap?.count,null,reviewState==='available'?[...seen.values()].filter(x=>x[1]).length:null,reviewState);
			for (const m of p.months) {
				const cohort = [...seen.values()].filter(([d])=>d.startsWith(m) && d>=job.dates[0] && d<=job.dates[1]);
				const known = cohort.length || reviewState === 'available';
				add('Reviews',m,(snap?.snapshot || reviews.stamp),null,null,known ? cohort.length : null,known ? cohort.filter(x=>x[1]).length : null,reviewState);
				const kw = tasks['keywords:'+m];
				let n = 0;
				for (const page of kw.pages) for (const [term,value,limit] of page.items || []) {
					add('Keywords',m,term,value,limit,(kw.error ? 'partial_' : '')+(value != null ? 'reported' : limit != null ? 'below_threshold' : 'unknown'));
					n++;
				}
				if (!n) add('Keywords',m,null,null,null,kw.error || 'none_returned');
			}
		}
		files['README.md'] = [
			'# GBP performance\n\nStarted '+job.started+' UTC (ISO). Packaged '+new Date().toISOString()+'. Study '+job.dates[0]+' through '+job.dates[1]+'.\n\n',
			'Acquisition uses complete local days through yesterday. Availability covers the study only. Unmatched contains registry exceptions, including SHA-256 references for absent domains, and request failures. The research builder resolves inventory references. Google Business Profile Performance API daily series, monthly keyword API, Business Information identity and v4 reviews. Site ID is the registry business key. Locations remain separate. Group only distinct locations within a site. No network totals. Import CSV fields as UTF-8 text.\n\n',
			'Maps and Search desktop/mobile impressions are separate exposures, never unique people across metrics. Calls, website and directions are interactions, not leads or completed calls. Bookings use Reserve with Google. Do not add to GA4 or Search Console. Keywords are month-wide even for clipped study months, may be masked, suppressed or below a strict threshold and cannot identify calls. No raw reviews. Review cohorts count visible reviews by creation date and how many now have replies, not reply dates or historical ratings. Snapshot date is UTC. Partial cohorts are lower bounds.\n\n',
			'Local calendar dates. Only dated points with omitted value become implicit zero. Missing dates, errors and unavailable series stay blank. Latest two completed days and later are provisional by policy. Totals cover observed days only. Compare windows separately, never add to the study. No deltas. Coverage lists request failures and gaps. Rejected 400 does not prove unsupported bookings.\n\n',
			checks+' populated metric intervals reconciled to normalized API daily points. '+complete+' complete, '+gaps+' partial or unavailable. Failed identities excluded from performance tables. See Coverage for details.\n'
		];
		return files;
	}

	const root = document.getElementById('sp-gbp-export');
	if (!root) return;
	const ui = Object.fromEntries([...root.querySelectorAll('[data-key]')].map(el=>[el.dataset.key,el]));
	const say = text => ui.status.textContent = text;
	const storage = 'sp-gbp-run-v2';
	let nextRead=0;
	let registry, job, controller, results, ready = false;
	async function request(task, key='', cursor='', lucas='') {
		for (let i=0; i<3; i++) {
			let data;
			try {
				if (controller && task!=='list') {
					const wait=nextRead-Date.now();
					if (wait>0) await new Promise(resolve=>setTimeout(resolve,wait));
					controller.signal.throwIfAborted();
					nextRead=Date.now()+350;
				}
				const response = await fetch(root.dataset.url,{method:'POST',cache:'no-store',signal:controller?.signal,
					body:new URLSearchParams({action:'sp_gbp_export',nonce:root.dataset.nonce,task,key,cursor,lucas,job:job?.id || ''})});
				if (response.status===409) return {error:'mapping_changed'};
				if (response.status===412) return {error:'verification_expired'};
				if (response.status===410) return {error:'cursor_expired'};
				if ([400,401,403].includes(response.status)) throw Error('Access or mapping changed. Refresh and check registry.');
				const json = await response.json();
				if (!json.success) throw Error('Access or mapping changed. Refresh and check registry.');
				data = json.data;
			} catch (e) {
				if (controller?.signal.aborted || e.message.startsWith('Access')) throw e;
				data = {error:'temporary'};
			}
			if (!['temporary','throttled'].includes(data.error) || i===2) return data;
			await new Promise(resolve=>setTimeout(resolve,(data.error==='throttled'?5000:1000)*2**i));
		}
	}
	function selection() {
		return registry.rows.filter(r=>ui.business.value==='*' || (ui.business.value==='five' && r.validation) || (r.key===ui.location.value &&
			(ui.business.value==='pilot' ? r.pilot : ui.business.value==='site:'+r.site)));
	}
	function preview() {
		const rows = selection();
		ui.preview.textContent = rows.length+' selected · '+rows.map(r=>r.domain+' / '+r.id).join(', ');
		ui.run.disabled = !rows.length;
		ready=false;
		ui.download.disabled = true;
	}
	function locations() {
		const b = ui.business.value;
		const rows = registry.rows.filter(r=>b==='pilot' ? r.pilot : b==='site:'+r.site);
		ui.location.replaceChildren(new Option(b==='five'?'Five customer validation':b==='*'?'Approved HVAC batch':'Choose a location',''),...rows.map(r=>new Option(r.domain+' / '+r.id,r.key)));
		if (rows.length===1) ui.location.value=rows[0].key;
		ui.location.disabled=['*','five'].includes(b);
		preview();
	}
	const inputs = [ui.business,ui.location,ui.start,ui.end,ui.compare];
	function busy(on) {
		inputs.forEach(el=>el.disabled=on || (el===ui.location && ['*','five'].includes(ui.business.value)));
		ui.run.disabled=on || !selection().length;
		ui.retry.disabled=on || !job;
		ui.cancel.disabled=!on;
		ui.download.disabled=on || !ready;
	}
	async function run(resume) {
		controller = new AbortController();
		ready=false;
		try {
			if (resume && Date.now()-Date.parse(job.started)>=21600000) throw Error('Run expired. Start fresh.');
			if (!resume && ui.business.value==='five' && new Set(selection().map(r=>r.domain)).size!==5)
				throw Error('Five distinct pinned sites required. Check skipped mappings.');
			if (!resume && ui.business.value==='*' && !confirm('Start '+selection().length+' locations? Proceed only after reviewing the five-customer ZIP.')) return;
			if (!resume) {
				job = {id:crypto.randomUUID().replaceAll('-',''),keys:selection().map(r=>r.key),
					dates:inputs.slice(2).map(el=>el.value),business:ui.business.value,started:new Date().toISOString()};
			}
			const p = plan(...job.dates);
			const rows = job.keys.map(k=>registry.rows.find(r=>r.key===k));
			if (!rows.length || rows.some(r=>!r)) throw Error('Mapping changed. Start a new selection.');
			sessionStorage.setItem(storage,JSON.stringify(job));
			busy(true);
			const previous=resume ? results : null;
			results = new Map();
			ui.progress.max = rows.length*p.tasks.length;
			ui.progress.value=0;
			let errors=0;
			for (const row of rows) {
				const tasks = {};
				results.set(row,tasks);
				for (const task of p.tasks) {
					const cached=previous?.get(row)?.[task];
					if (task!=='verify' && cached?.done && !cached.error) {
						tasks[task]=cached;
						ui.progress.value++;
						continue;
					}
					const t = tasks[task] = {pages:[],stamp:date(new Date())};
					const seen = new Set();
					let cursor='';
					do {
						controller.signal.throwIfAborted();
						say((results.size)+'/'+rows.length+' · '+row.domain+' · '+task+' · page '+(seen.size+1));
						let data = await request(task,row.key,cursor);
						if (task==='verify' && data.error==='confirm_lucas_address' && job.business==='pilot' &&
							confirm('Google matched the Lovejoy name, website and location ID but omitted city or state. Only click OK if you independently verified location '+row.id+' is Lovejoy HVAC in Lucas, Texas. Otherwise cancel.')) {
							data = await request(task,row.key,cursor,'yes');
						}
						if (data.error==='verification_expired' && task!=='verify') {
							const check=await request('verify',row.key);
							if (!check.error) data=await request(task,row.key,cursor);
						}
						if (data.error==='cursor_expired' && !t.restarted) {
							t.restarted=true;
							t.pages=[];
							seen.clear();
							cursor='';
							data=await request(task,row.key);
						}
						if (data.error) { t.error=data.error; break; }
						t.pages.push(data);
						cursor = data.next || '';
						if (cursor && seen.has(cursor)) { t.error='pagination_loop'; break; }
						seen.add(cursor);
					} while (cursor);
					t.done=true;
					ui.progress.value++;
					if (t.error) {
						errors++;
						if (task==='verify') { ui.progress.value+=p.tasks.length-1; break; }
					}
				}
			}
			ready=true;
			const failure = rows.length===1 && results.get(rows[0]).verify.error;
			if (failure) say('Verification stopped: '+failure+'. No performance data requested.');
			else say('Finished · '+errors+' request failures. '+(errors?'Check Coverage or retry.':'Check Coverage for missing dates.'));
		} catch(e) { say(controller.signal.aborted ? 'Cancelled. Retry to resume.' : e.message); }
		finally { busy(false); }
	}
	ui.download.onclick=async()=>{
		controller=new AbortController();
		busy(true);
		try {
			for (const row of results.keys()) {
				let auth=await request('download',row.key);
				if (auth?.error==='verification_expired') {
					const check=await request('verify',row.key);
					if (!check.error) auth=await request('download',row.key);
					else auth={error:'mapping_changed'};
				}
				if (auth?.error==='mapping_changed' || (auth!==true && results.get(row)?.verify.error)) {
					results.delete(row);
					registry.skip.push(row.domain+' '+row.key+' mapping_changed');
				} else if (auth!==true) throw Error('Download authorization failed.');
			}
			const a=document.createElement('a');
			a.href=URL.createObjectURL(zip(report(job,registry.metrics,results,registry.skip)));
			a.download='BP2-GBP-'+(job.business==='five'?'Five':job.business!=='*' && [...results.keys()][0]?.pilot?'Lovejoy':'HVAC')+'.zip';
			a.click();
			setTimeout(()=>URL.revokeObjectURL(a.href),30000);
			say('Download requested. Verify the ZIP and Coverage.');
		} catch(e) { say(e.message); }
		finally { busy(false); }
	};
	ui.run.disabled=true;
	ui.run.onclick=()=>run(false);
	ui.retry.onclick=()=>{
		if (!job) return;
		if (job.business==='*' && !confirm('Resume approved HVAC batch for '+job.keys.length+' locations?')) return;
		ui.business.value=job.business;
		locations();
		if (!['*','five'].includes(job.business)) ui.location.value=job.keys[0];
		job.dates.forEach((d,i)=>inputs[i+2].value=d);
		ui.preview.textContent='Resuming: '+job.keys.join(', ');
		run(true);
	};
	ui.cancel.onclick=()=>controller.abort();
	ui.business.onchange=locations;
	inputs.slice(1).forEach(el=>el.onchange=preview);
	request('list').then(data=>{
		if (!data.rows) throw Error('Registry unavailable');
		registry=data;
		ui.skip.textContent=data.skip.join(' · ') || 'None';
		ui.business.replaceChildren(new Option('Lovejoy HVAC · Lucas pilot','pilot'),
			...[...new Map(data.rows.map(r=>[r.site,r.domain]))].map(([id,d])=>new Option(d,'site:'+id)),
			new Option('Five customer validation','five'),
			new Option('All approved HVAC locations','*'));
		locations();
		const saved=JSON.parse(sessionStorage.getItem(storage) || 'null');
		if (saved && Date.now()-Date.parse(saved.started)<21600000 && saved.keys.every(k=>data.rows.some(r=>r.key===k))) {
			job=saved;
			ui.retry.disabled=false;
			say('Retry resumes the previous '+saved.keys.length+' location run ('+saved.dates.join(', ')+'). Run selected starts fresh.');
		}
	}).catch(e=>say(e.message));
})();
