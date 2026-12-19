jQuery(function($){
 $('.foa-choose-logo').on('click',function(){const box=$(this).closest('.foa-logo');const frame=wp.media({title:'Select or upload logo',library:{type:'image'},multiple:false});frame.on('select',function(){const a=frame.state().get('selection').first().toJSON();box.find('input').val(a.id);box.find('.foa-logo-preview').empty().append($('<img>',{src:a.url,alt:a.alt||'Logo preview'}));});frame.open();});
 $('.foa-remove-logo').on('click',function(){const box=$(this).closest('.foa-logo');box.find('input').val('0');box.find('.foa-logo-preview').text('No logo selected');});
 $('.foa-color').each(function(){const field=$(this);if(/^#[0-9a-f]{3,6}$/i.test(field.val())) field.wpColorPicker();});
});
