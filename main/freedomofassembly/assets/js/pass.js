const code=document.querySelector('#code').textContent,qr=qrcode(0,'M');
qr.addData(code);qr.make();document.querySelector('#qr').innerHTML=qr.createSvgTag(7,28);
document.querySelector('#download').onclick=()=>{
 const pdf=new jspdf.jsPDF(),brand=getComputedStyle(document.querySelector('#pass')).getPropertyValue('--brand').trim();
 pdf.setFillColor(brand);pdf.rect(0,0,210,6,'F');pdf.setTextColor(brand);
 const logo=document.querySelector('#logo');
 if(logo&&logo.naturalWidth){try{const s=Math.min(48/logo.naturalWidth,14/logo.naturalHeight);pdf.addImage(logo,'PNG',18,10,logo.naturalWidth*s,logo.naturalHeight*s)}catch{}}
 let y=31;
 for(const el of document.querySelectorAll('#pass small,#pass h1,#pass p')){
  const size=el.tagName==='H1'?20:12;pdf.setFontSize(size);
  for(const line of pdf.splitTextToSize(el.textContent,174)){if(y>275){pdf.addPage();y=20}pdf.text(line,18,y);y+=size*.45}y+=3;
 }
 if(y>218){pdf.addPage();y=20}
 const n=qr.getModuleCount(),s=48/n;pdf.setFillColor('#000000');
 for(let i=0;i<n;i++)for(let j=0;j<n;j++)if(qr.isDark(i,j))pdf.rect(81+j*s,y+6+i*s,s+.02,s+.02,'F');
 pdf.text(code,105,y+63,{align:'center'});pdf.save('admission-ticket.pdf')
};
