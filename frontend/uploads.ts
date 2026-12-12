export const ACCEPT='.pdf,.jpg,.jpeg,.png,.xlsx';
export const fileSize=(bytes:number)=>bytes>=1048576?`${(bytes/1048576).toFixed(1)} МБ`:`${Math.max(1,Math.round(bytes/1024))} КБ`;
