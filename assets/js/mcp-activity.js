(function(){
    function init(){
        var root=document.querySelector('.pcm #activity');
        if(!root)return;
        var search=root.querySelector('#pcm-activity-search'), result=root.querySelector('#pcm-activity-result');
        var rows=Array.from(root.querySelectorAll('tbody tr')), prev=root.querySelector('#pcm-activity-prev'), next=root.querySelector('#pcm-activity-next');
        var count=root.querySelector('#pcm-activity-count'), empty=root.querySelector('#pcm-activity-empty'), page=0, size=10;
        function render(){
            var term=search.value.trim().toLowerCase(), value=result.value;
            var matches=rows.filter(function(row){return (!value||row.dataset.result===value)&&(row.textContent+' '+(row.querySelector('[data-event]')||{dataset:{event:''}}).dataset.event).toLowerCase().includes(term);});
            var pages=Math.max(1,Math.ceil(matches.length/size));
            page=Math.min(page,pages-1);
            rows.forEach(function(row){row.hidden=true;});
            matches.slice(page*size,(page+1)*size).forEach(function(row){row.hidden=false;});
            empty.hidden=matches.length>0||rows.length===0;
            count.textContent=matches.length ? 'Showing '+(page*size+1)+' to '+Math.min((page+1)*size,matches.length)+' of '+matches.length : '0 entries';
            prev.disabled=page===0;next.disabled=page>=pages-1;
        }
        search.addEventListener('input',function(){page=0;render();});
        result.addEventListener('change',function(){page=0;render();});
        prev.addEventListener('click',function(){if(page>0)page--;render();});
        next.addEventListener('click',function(){page++;render();});
        root.querySelector('#pcm-activity-refresh').addEventListener('click',function(e){e.preventDefault();window.location.hash='activity';window.location.reload();});
        render();
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
