(() => {
    if (customElements.get('marketplace-banners')) return;

    const styles = `
        :host{display:block;color:#fff;font:16px/1.45 system-ui;container-type:inline-size}
        *{box-sizing:border-box}section{position:relative;margin:0 0 18px}
        article{border-radius:18px;overflow:hidden;position:relative;background:#143c3c;isolation:isolate}
        article>a,article>div{display:flex;flex-direction:column;justify-content:center;align-items:start;min-height:clamp(250px,37cqw,540px);padding:7% 7% 82px;color:inherit;text-decoration:none}
        article>a:focus-visible{outline:4px solid #ffc862;outline-offset:-5px}
        picture,img,article:before{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:-2}
        article:before{content:'';background:linear-gradient(90deg,#031719df,transparent 95%),linear-gradient(0deg,#07141580,transparent 36%);z-index:-1}
        strong{font-size:clamp(26px,4.7cqw,72px);line-height:1.04;letter-spacing:-.035em;max-width:18ch;overflow-wrap:anywhere}
        span{margin-top:12px;max-width:48ch;overflow-wrap:anywhere}
        b{background:white;color:#103534;padding:10px 19px;border-radius:24px;margin-top:20px;font-size:15px}
        time{margin-top:14px;font-variant-numeric:tabular-nums;font-weight:bold}
        nav{position:absolute;bottom:20px;left:7%;display:flex;align-items:center;gap:10px}
        button{background:#092529ba;color:white;border:1px solid #ffffff90;border-radius:30px;font:inherit;padding:7px 14px;cursor:pointer}
        button:hover{background:#123c40}
        .announcement>a,.announcement>div{min-height:0;flex-flow:row wrap;gap:12px;align-items:center;padding:13px 18px}
        .announcement strong{font-size:17px;letter-spacing:0;max-width:100%}
        .announcement span,.announcement b{margin:0;font-size:14px}
        .announcement b{padding:5px 12px}
        @container(max-width:540px){article:not(.announcement)>a,article:not(.announcement)>div{min-height:360px;justify-content:end}
        article:before{background:linear-gradient(0deg,#031719f0,transparent)}}
    `;
    function node(tag, text) {
        const element = document.createElement(tag);
        if (text != null) element.textContent = text;
        return element;
    }

    class MarketplaceBanners extends HTMLElement {
        constructor() {
            super();
            this.attachShadow({mode:'open'});
        }
        connectedCallback() {
            this.endpoint = (this.getAttribute('api') || '/api/v1').replace(/\/$/,'') + '/banners';
            this.seen = new Set();
            this.previous = null;
            if (!this.hasAttribute('manual')) this.load();
        }
        disconnectedCallback() {
            clearInterval(this.clock);
            this.observer?.disconnect();
            this.request?.abort();
        }
        async load() {
            this.request?.abort();
            this.request = new AbortController();
            try {
                const res = await fetch(this.endpoint, {signal:this.request.signal,cache:'no-store',headers:{Accept:'application/json'}});
                if (!res.ok) throw Error('Banner feed unavailable');
                const {data} = await res.json();
                const signature = JSON.stringify(data);
                if (this.isConnected && this.previous !== signature) {
                    this.previous = signature;
                    this.render(data);
                }
            } catch (error) {
                if (error.name !== 'AbortError') this.dispatchEvent(new Event('banner-error'));
            }
        }
        target(row) {
            const value = encodeURIComponent(row.target_value || '');
            const routes = {product:'/products/'+value, category:'/products?category='+value,
                vendor:'/vendors/'+value, latest_arrivals:'/latest-arrivals', products:'/products'};
            if (row.target_type === 'custom') return /^https:\/\//.test(row.target_value) ? row.target_value : '';
            return routes[row.target_type] ? (this.getAttribute('store') || '').replace(/\/$/,'') + routes[row.target_type] : '';
        }
        track(id,event) {
            if (this.hasAttribute('preview')) return;
            fetch(this.endpoint+'/'+id+'/events', {method:'POST', keepalive:true,
                headers:{Accept:'application/json'},body:new URLSearchParams({event})}).catch(()=>{});
        }
        card(row, first) {
            const article = node('article');
            article.dataset.id = row.id;
            article.className = row.type;
            const url = this.target(row);
            const content = node(url && !this.hasAttribute('manual') ? 'a' : 'div');
            if (content.tagName === 'A') {
                content.href = url;
                content.onclick = () => this.track(row.id,'click');
            }
            if (row.desktop_image) {
                const picture = node('picture');
                if (row.mobile_image) {
                    const source = node('source');
                    source.media = '(max-width: 640px)';
                    source.srcset = row.mobile_image;
                    picture.append(source);
                }
                const img = node('img');
                img.alt = '';
                img.loading = first ? 'eager' : 'lazy';
                img.src = row.desktop_image;
                picture.append(img);
                content.append(picture);
            }
            content.append(node('strong',row.title));
            if (row.subtitle) content.append(node('span',row.subtitle));
            if (row.type === 'flash_sale' && row.ends_at) {
                const timer = node('time');
                timer.dateTime = row.ends_at;
                content.append(timer);
            }
            if (row.cta) content.append(node('b',row.cta));
            article.append(content);
            return article;
        }
        render(rows) {
            this.observer?.disconnect();
            clearInterval(this.clock);
            const root = this.shadowRoot;
            root.replaceChildren(node('style', styles));
            this.observer = new IntersectionObserver(entries => {
                for (const e of entries) {
                    const id = e.target.dataset.id;
                    if (e.intersectionRatio >= .5 && !this.seen.has(id)) {
                        this.seen.add(id);
                        this.track(id,'impression');
                    }
                }
            }, {threshold:.5});
            const heroes = rows.filter(row=>row.type === 'hero');
            let first = true;
            let advance;
            for (const row of rows) {
                const hero = row.type === 'hero';
                if (hero && row !== heroes[0]) continue;
                const section = node('section');
                const slides = (hero ? heroes : [row]).map(item => {
                    const card = this.card(item,first);
                    if (item.desktop_image) first = false;
                    section.append(card);
                    this.observer.observe(card);
                    return card;
                });
                if (slides.length > 1) {
                    let index = 0, paused = matchMedia('(prefers-reduced-motion: reduce)').matches;
                    const nav = node('nav'), count = node('output');
                    function move(delta) {
                        index = (index + delta + slides.length) % slides.length;
                        slides.forEach((slide,i)=>slide.hidden = i !== index);
                        count.textContent = (index+1)+' / '+slides.length;
                    }
                    function control(label,action) {
                        const btn = node('button',label);
                        btn.type = 'button'; btn.onclick = action; nav.append(btn);
                        return btn;
                    }
                    control('←',()=>move(-1)).setAttribute('aria-label','Previous slide');
                    nav.append(count);
                    control('→',()=>move(1)).setAttribute('aria-label','Next slide');
                    const pause = control(paused?'Play':'Pause',()=>{
                        paused = !paused;
                        pause.textContent = paused?'Play':'Pause';
                    });
                    section.append(nav);
                    let start;
                    section.ontouchstart = e=>start=e.touches[0].clientX;
                    section.ontouchend = e=>{
                        const dx = e.changedTouches[0].clientX-start;
                        if (Math.abs(dx)>50) move(dx<0?1:-1);
                    };
                    advance = ()=>{
                        if (!paused && !document.hidden && !section.matches(':hover') && !section.querySelector('a:focus')) move(1);
                    };
                    move(0);
                }
                root.append(section);
            }
            this.dispatchEvent(new CustomEvent('banner-count',{detail:rows.length}));
            let elapsed = 0;
            const tick = () => {
                const now = Date.now();
                if (!this.hasAttribute('manual')) {
                    const active = rows.filter(r=>!r.ends_at || Date.parse(r.ends_at)>now);
                    if (active.length !== rows.length) return this.render(active);
                    if (elapsed && elapsed%60===0) this.load();
                }
                for (const timer of root.querySelectorAll('time')) {
                    const seconds = Math.max(0, Math.ceil((Date.parse(timer.dateTime)-now)/1000));
                    timer.textContent = Math.floor(seconds/86400)+'d '+[Math.floor(seconds/3600)%24,Math.floor(seconds/60)%60,seconds%60].map(n=>String(n).padStart(2,'0')).join(':');
                }
                if (elapsed && elapsed%6===0) advance?.();
                elapsed++;
            };
            if (!this.hasAttribute('manual') || root.querySelector('time')) {
                this.clock = setInterval(tick,1000);
            }
            tick();
        }
    }
    customElements.define('marketplace-banners', MarketplaceBanners);
})();
