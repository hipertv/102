(() => {
  'use strict';
  document.querySelectorAll('[data-logo-input]').forEach(input=>{
    input.addEventListener('change',()=>{
      const file=input.files?.[0];if(!file)return;
      const key=input.dataset.logoInput;const img=document.querySelector(`[data-logo-preview="${key}"] img`);if(!img)return;
      const url=URL.createObjectURL(file);img.onload=()=>URL.revokeObjectURL(url);img.src=url;
    });
  });
  document.querySelectorAll('[data-color-picker]').forEach(picker=>{
    const key=picker.dataset.colorPicker;const text=document.querySelector(`[data-color-text="${key}"]`);
    picker.addEventListener('input',()=>{if(text)text.value=picker.value.toUpperCase();});
    text?.addEventListener('input',()=>{if(/^#[0-9a-f]{6}$/i.test(text.value.trim()))picker.value=text.value.trim();});
  });
})();
