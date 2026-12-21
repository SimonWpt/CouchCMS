<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='CsSeed' />
<cms:set seeded="<cms:pages masterpage='cs-shop.php' page_name='apfel' show_future_entries='1' count_only='1' />" />
<cms:if k_user_access_level ge '10'><cms:if seeded=='0'>
    <cms:capture into='fotos' is_json='1'>[{"cs_image":"/img/a.jpg","cs_caption":"Foto A"},{"cs_image":"/img/b.jpg","cs_caption":"Foto B"}]</cms:capture>
    <cms:db_persist _masterpage='cs-shop.php' _mode='create' _invalidate_cache='0' k_page_title='Apfel' k_page_name='apfel' k_publish_date='2026-01-05 08:00:00' k_page_foldername='neu' cs_text='<p>Ein <em>roter</em> Apfel mit etwas mehr Text für den Auszug.</p>' cs_images=fotos><cms:if k_error>SEED-ERROR apfel <cms:show k_error /></cms:if></cms:db_persist>
    <cms:db_persist _masterpage='cs-shop.php' _mode='create' _invalidate_cache='0' k_page_title='Birne &amp; Co' k_page_name='birne' k_publish_date='2026-01-06 08:00:00' k_page_foldername='alt' cs_text='<p>Eine Birne.</p>' cs_html='<iframe src="about:blank"></iframe>'><cms:if k_error>SEED-ERROR birne <cms:show k_error /></cms:if></cms:db_persist>
    <cms:db_persist _masterpage='cs-shop.php' _mode='create' _invalidate_cache='0' k_page_title='Clementine' k_page_name='clementine' k_publish_date='2026-01-07 08:00:00' k_page_foldername='neu' cs_text='<p>Klein.</p>'><cms:if k_error>SEED-ERROR clementine <cms:show k_error /></cms:if></cms:db_persist>
    <cms:pages masterpage='cs-shop.php' page_name='default-page-for-cs-shop-php-please-change-this-title' show_future_entries='1'>
        <cms:db_persist _masterpage='cs-shop.php' _page_id=k_page_id _mode='edit' _invalidate_cache='0' k_page_title='Standard' k_page_name='standard' k_publish_date='2026-01-01 08:00:00'><cms:if k_error>SEED-ERROR standard <cms:show k_error /></cms:if></cms:db_persist>
    </cms:pages>
</cms:if></cms:if>
SEEDED=<cms:pages masterpage='cs-shop.php' page_name='apfel,birne,clementine,standard' count_only='1' />
<?php COUCH::invoke(); ?>
