<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Banners · {{ config('app.name') }}</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f6f5;color:#183532;font:15px/1.5 system-ui}
header,.bar,.buttons{display:flex;gap:12px;align-items:center;flex-wrap:wrap}header,.bar{justify-content:space-between}
header{background:#153834;padding:16px 5%;color:white}header a{color:white}main{max-width:1140px;margin:34px auto;padding:0 18px}
h1,h2,p{margin:0 0 12px}h1{font-size:30px;letter-spacing:-1px}h2{font-size:19px}
p,small{color:#506960}small{display:block}input,select,button,.link{font:inherit;border-radius:8px;padding:9px 12px}
input,select{width:100%;border:1px solid #b8cbc6;background:white;margin-top:5px;color:inherit}label{display:block;font-weight:600}
button,.link{cursor:pointer;border:none;background:#09695b;color:white;font-weight:600;text-decoration:none}
button:hover,.link:hover{filter:brightness(.91)}button:disabled{opacity:.5;cursor:default}.quiet{background:#e4eeeb;color:#13564b}.danger{color:#932927;background:#fff0ed}
form,.card,article{padding:22px;background:white;border:1px solid #dae5df;border-radius:15px;margin:14px 0}
#login{max-width:420px;margin:10vh auto}#login label{margin-bottom:15px}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.wide{grid-column:1/-1}
#notice:not(:empty){position:sticky;top:8px;padding:12px;border-radius:10px;background:#fff1cf;color:#713e06;z-index:3}
article{display:grid;grid-template-columns:100px minmax(140px,1fr) auto auto;align-items:center;gap:16px;padding:14px;cursor:grab}
article img,.thumb{width:100px;height:68px;object-fit:cover;border-radius:9px;background:#deeee9;display:grid;place-items:center}
article strong{overflow-wrap:anywhere}article.over{outline:2px solid #087560}
.buttons{gap:6px}.buttons button{font-size:14px;padding:7px 10px}
input[type=checkbox]{width:auto;accent-color:#09695b}#preview{margin:18px auto 0}#editor{max-width:850px;margin:0 auto 26px}
#metrics{display:flex;gap:28px;flex-wrap:wrap}#metrics strong{display:block;font-size:21px}#metrics div{overflow-wrap:anywhere;max-width:100%}
@media(max-width:850px){article{grid-template-columns:100px 1fr}article .buttons{grid-column:1/-1}.grid{grid-template-columns:1fr}form{padding:15px}main{margin:20px auto}}
</style>
<script src="/marketplace-banners.js"></script>
</head>
<body>
<header><strong>{{ config('app.name') }} · Admin</strong><div class="buttons"><a href="/admin/categories">Categories</a><button class="quiet" id="logout" hidden>Sign out</button></div></header>
<main>
<div role="status" id="notice"></div>
<form id="login" method="post">
<h1>Admin sign in</h1><p>Manage homepage banners and promotions.</p>
<label>Email<input id="email" type="email" autocomplete="username" required></label>
<label>Password<input id="password" type="password" autocomplete="current-password" required></label>
<button>Sign in</button>
</form>
<section id="panel" hidden>
<div class="bar"><h1>Homepage banners</h1><div class="buttons"><a class="link quiet" href="/banners/preview" target="_blank" rel="noopener">View live preview ↗</a><button id="create">+ New banner</button></div></div>
<form id="editor" hidden method="post">
<h2 id="heading"></h2>
<div class="grid">
<label>Placement<select name="type">
@foreach(\App\Models\Banner::TYPES as $type)
<option value="{{ $type }}">{{ ucfirst(str_replace('_',' ',$type)) }}</option>
@endforeach
</select></label>
<label>Display order<input name="sort_order" type="number" min="0" max="1000000" required></label>
<label class="wide">Title<input name="title" maxlength="150" required></label>
<label>Subtitle<input name="subtitle" maxlength="255"></label>
<label>Button text<input name="cta" maxlength="60" placeholder="Shop now"></label>
<label>Destination<select name="target_type">
@foreach(\App\Models\Banner::TARGETS as $target)
<option value="{{ $target }}">{{ ucfirst(str_replace('_',' ',$target)) }}</option>
@endforeach
</select></label>
<label id="destination">Destination value<input name="target_value" maxlength="2048"></label>
<label>Starts ({{ config('shop.timezone') }})<input type="datetime-local" name="starts_at" step="1"></label>
<label>Ends ({{ config('shop.timezone') }})<input type="datetime-local" name="ends_at" step="1"></label>
<div class="wide"><small>Leave dates blank for no time limit. Flash sales need an end time.</small></div>
<label>Desktop image<input type="file" name="desktop_image" accept="image/jpeg,image/png,image/webp"></label>
<label>Mobile image (optional)<input type="file" name="mobile_image" accept="image/jpeg,image/png,image/webp"></label>
<small class="wide">JPEG, PNG or WebP up to 2 MB each. Desktop is required except for announcements. Leave files blank to keep current images.</small>
<label><input name="remove_mobile" type="checkbox" value="1"> Use desktop image on mobile</label>
<label><input name="is_active" type="checkbox"> Enable within schedule</label>
</div>
<div class="bar" style="margin-top:22px"><strong>Preview</strong><label><input id="mobile" type="checkbox"> Mobile layout</label></div>
<marketplace-banners manual preview id="preview"></marketplace-banners>
<div class="buttons"><button>Save banner</button><button id="cancel" type="button" class="quiet">Cancel</button></div>
</form>
<div class="card" id="metrics"></div>
<p>Drag banners or use the arrows to reorder. Hero slides appear together at the first hero position. Counts include repeat visits.</p>
<div id="list"></div>
</section>
</main>
<script>
const el=id=>document.getElementById(id), editor=el('editor'), fields=editor.elements;
const zone = @json(config('shop.timezone'));
const base='admin/banners';
let token='',rows=[],current=null,busy=false,dragged=null;
const urls = new Map();
function reset(){
    token='';rows=[];el('login').hidden=false;el('panel').hidden=el('logout').hidden=true;
    el('list').replaceChildren();el('metrics').replaceChildren();closeEditor();
}
async function api(path,method='GET',payload){
    const headers={Accept:'application/json'};
    if(token)headers.Authorization='Bearer '+token;
    const multipart=payload instanceof FormData;
    if(payload&&!multipart)headers['Content-Type']='application/json';
    const res=await fetch('/api/v1/'+path,{method,headers,body:multipart?payload:JSON.stringify(payload),cache:'no-store'});
    if(res.status===401)reset();
    if(res.status===204)return;
    const data=await res.json();
    if(!res.ok)throw Error(Object.values(data.errors||{}).flat().join(' ')||data.message||'Request failed');
    return data;
}
async function run(action){
    if(busy)return;
    busy=true;el('notice').textContent='';
    try{await action()}catch(error){el('notice').textContent=error.message}
    finally{busy=false}
}
function make(tag,text){
    const n=document.createElement(tag);
    if(text!=null)n.textContent=text;
    return n;
}
function localTime(value){
    if(!value)return '';
    const parts=new Intl.DateTimeFormat('en-GB',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).formatToParts(new Date(value));
    const p=Object.fromEntries(parts.map(x=>[x.type,x.value]));
    return p.year+'-'+p.month+'-'+p.day+'T'+p.hour+':'+p.minute+':'+p.second;
}
function closeEditor(){
    for(const value of urls.values())URL.revokeObjectURL(value);
    urls.clear();current=null;editor.reset();editor.hidden=true;
    el('preview').render([]);
}
function edit(item){
    closeEditor();current=item;
    el('heading').textContent=item?'Edit banner':'New banner';
    for(const name of ['title','subtitle','cta','target_value'])fields[name].value=item?.[name]??'';
    fields.type.value=item?.type??'hero';fields.target_type.value=item?.target_type??'none';
    fields.sort_order.value=item?.sort_order??((rows.at(-1)?.sort_order??-1)+1);
    fields.is_active.checked=!!item?.is_active;
    for(const name of ['starts_at','ends_at'])fields[name].value=localTime(item?.[name]);
    editor.hidden=false;preview();editor.scrollIntoView({block:'start'});fields.title.focus({preventScroll:true});
}
function preview(){
    const data=Object.fromEntries(new FormData(editor));
    const hints={category:'Category slug',product:'Product slug',vendor:'Vendor user ID',custom:'https://…'};
    const hint=hints[data.target_type];
    el('destination').hidden=!hint;fields.target_value.required=!!hint;fields.target_value.placeholder=hint||'';
    fields.ends_at.required=data.type==='flash_sale';
    fields.desktop_image.required=data.type!=='announcement'&&!current?.desktop_image;
    for(const key of ['desktop_image','mobile_image'])data[key]=urls.get(key)||current?.[key];
    if(fields.remove_mobile.checked)data.mobile_image=null;
    const mobile=el('mobile').checked;
    el('preview').style.maxWidth=mobile?'375px':'100%';
    if(mobile&&data.mobile_image)data.desktop_image=data.mobile_image;
    data.title ||= 'Banner title';
    if(data.ends_at){
        const d=new Date(data.ends_at+'Z');
        data.ends_at=new Date(+d+(+d-Date.parse(localTime(d)+'Z'))).toISOString();
    }
    el('preview').render([data]);
}
editor.oninput=e=>{
    const field=e.target;
    if(field.type==='file'){
        if(urls.has(field.name))URL.revokeObjectURL(urls.get(field.name));
        urls.delete(field.name);
        if(field.files[0])urls.set(field.name,URL.createObjectURL(field.files[0]));
        if(field.name==='mobile_image')fields.remove_mobile.checked=false;
    }
    preview();
};
editor.onsubmit=e=>{
    e.preventDefault();
    run(async()=>{
        const data=new FormData(editor);
        for(const key of ['desktop_image','mobile_image'])if(!fields[key].files.length)data.delete(key);
        if(fields.remove_mobile.checked)data.delete('mobile_image');
        for(const key of ['starts_at','ends_at']){
            const date=data.get(key);
            if(date)data.set(key,date.replace('T',' ')+(date.length===16?':00':''));
        }
        data.set('is_active',fields.is_active.checked?'1':'0');
        if(current)data.set('_method','PATCH');
        await api(base+(current?'/'+current.id:''),'POST',data);
        closeEditor();await load();el('notice').textContent='Banner saved.';
    });
};
function move(from,to){
    run(async()=>{
        const ids=rows.map(r=>r.id);
        ids.splice(to,0,ids.splice(from,1)[0]);
        await api(base+'/reorder','PUT',{ids});closeEditor();await load();
    });
}
function render(){
    const metrics=el('metrics'),list=el('list');
    metrics.replaceChildren();list.replaceChildren();
    const views=rows.reduce((s,r)=>s+r.impressions,0), clicks=rows.reduce((s,r)=>s+r.clicks,0);
    const top=rows.slice().sort((a,b)=>b.clicks-a.clicks)[0];
    for(const [label,value] of [['Impressions',views],['Clicks',clicks],['Click-through rate',(views?(100*clicks/views).toFixed(2):0)+'%'],['Most clicked',top?.clicks?top.title:'—']]){
        const box=make('div');box.append(make('small',label),make('strong',value));metrics.append(box);
    }
    if(!rows.length)list.textContent='No banners yet. Create a banner to preview your first promotion.';
    rows.forEach((row,i)=>{
        const line=make('article'),details=make('div'),stats=make('div'),buttons=make('div');
        const status=!row.is_active?'Disabled':Date.parse(row.ends_at)<=Date.now()?'Expired':Date.parse(row.starts_at)>Date.now()?'Scheduled':'Enabled';
        line.draggable=true;line.ondragstart=e=>{dragged=i;e.dataTransfer.setData('text/plain',String(i))};
        line.ondragover=e=>{e.preventDefault();line.classList.add('over')};
        line.ondragleave=()=>line.classList.remove('over');
        line.ondragend=()=>{dragged=null;document.querySelectorAll('.over').forEach(n=>n.classList.remove('over'))};
        line.ondrop=e=>{e.preventDefault();line.classList.remove('over');if(dragged!=null&&dragged!==i)move(dragged,i)};
        if(row.desktop_image){const img=make('img');img.src=row.desktop_image;img.alt='';img.draggable=false;line.append(img)}
        else{const tile=make('div','Aa');tile.className='thumb';line.append(tile)}
        details.append(make('strong',row.title),make('small',row.type.replaceAll('_',' ')+' · '+status));
        if(row.ends_at)details.append(make('small','Ends '+localTime(row.ends_at).replace('T',' ')));
        stats.append(make('small',row.impressions+' views · '+row.clicks+' clicks'),make('strong',row.ctr_percent+'% CTR'));
        buttons.className='buttons';
        function add(label,handler,style='quiet'){
            const b=make('button',label);b.className=style;b.onclick=handler;buttons.append(b);return b;
        }
        add('↑',()=>move(i,i-1)).disabled=i===0;
        add('↓',()=>move(i,i+1)).disabled=i===rows.length-1;
        add('Edit',()=>edit(row),'');
        add(row.is_active?'Disable':'Enable',()=>run(async()=>{
            await api(base+'/'+row.id+'/status','PATCH',{is_active:!row.is_active});closeEditor();await load();
        }));
        add('Delete',()=>{if(confirm('Delete '+row.title+' and its images?'))run(async()=>{
            await api(base+'/'+row.id,'DELETE');closeEditor();await load();
        })},'danger');
        line.append(details,stats,buttons);list.append(line);
    });
}
async function load(){rows=(await api(base)).data;render()}
el('login').onsubmit=e=>{
    e.preventDefault();run(async()=>{
        const response=await api('auth/login','POST',{email:el('email').value,password:el('password').value,panel:'admin'});
        token=response.token;el('login').reset();await load();el('login').hidden=true;el('panel').hidden=el('logout').hidden=false;
    });
};
el('logout').onclick=()=>run(async()=>{try{await api('auth/logout','POST')}finally{reset()}});
el('create').onclick=()=>edit(null);
el('cancel').onclick=closeEditor;
</script>
</body>
</html>
