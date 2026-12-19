const find=document.querySelector('#find');
find.oninput=()=>document.querySelectorAll('article').forEach(row=>row.hidden=!row.firstChild.textContent.toLowerCase().includes(find.value.toLowerCase()));
const camera=document.querySelector('#camera'),video=document.querySelector('video'),feedback=document.querySelector('#feedback');
let stream;
function stopCapture(){
 if(stream)stream.getTracks().forEach(t=>t.stop());
 stream=null;if(video)video.hidden=true;if(camera)camera.textContent='Scan ticket';
}
window.addEventListener('pagehide',stopCapture);
if(camera)camera.onclick=async()=>{
 if(stream){stopCapture();return}
 try{
  camera.disabled=true;feedback.textContent='';
  stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}},audio:false});
  video.srcObject=stream;video.hidden=false;await video.play();camera.textContent='Stop camera';
  const canvas=document.createElement('canvas'),ctx=canvas.getContext('2d',{willReadFrequently:true}),current=stream;
  function scan(){
   if(stream!==current)return;
   canvas.width=Math.min(800,video.videoWidth);canvas.height=canvas.width*video.videoHeight/video.videoWidth;
   ctx.drawImage(video,0,0,canvas.width,canvas.height);
   const qr=jsQR(ctx.getImageData(0,0,canvas.width,canvas.height).data,canvas.width,canvas.height);
   if(qr&&/^[A-F0-9]{20}$/.test(qr.data)){
    stopCapture();const field=document.querySelector('#manual');field.value=qr.data;field.form.requestSubmit();return
   }
   setTimeout(scan,160)
  }
  scan()
 }catch(e){stopCapture();feedback.textContent='Camera unavailable. Enter the code or search by name.'}finally{camera.disabled=false}
};
// Only update the roster when the desk is idle, leaving settings and camera intact.
const refresh=document.querySelector('#foa-refresh');
let refreshing=false;
function idleDesk(){
 return refresh?.checked&&!refreshing&&!document.hidden&&!stream&&!find.value&&!document.querySelector('details[open]')&&!document.querySelector('#manual')?.value&&!document.activeElement?.closest('form')&&!camera?.disabled
}
setInterval(async()=>{
 if(!idleDesk())return;
 refreshing=true;
 try{
  const res=await fetch(location.href,{cache:'no-store',credentials:'same-origin'});
  if(!res.ok||res.redirected)throw Error();
  const next=new DOMParser().parseFromString(await res.text(),'text/html');
  if(!next.querySelector('.stats'))throw Error();
  refreshing=false;if(!idleDesk())return;
  document.querySelector('.stats').replaceWith(next.querySelector('.stats'));
  document.querySelectorAll('article').forEach(row=>row.remove());
  document.querySelector('main').append(...next.querySelectorAll('article'));
 }catch{refresh.checked=false;refresh.parentElement.append(' Refresh paused. Reload to check your connection or login.')}
 finally{refreshing=false}
},20000);
