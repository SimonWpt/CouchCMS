<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='AddonsSeed' />
<cms:if k_user_access_level ge '10'>
<cms:set tpl="<cms:gpc 'tpl' method='get' />" /><cms:set t1="<cms:gpc 'absatz' method='get' />" /><cms:set t2="<cms:gpc 'zitat' method='get' />" />
<cms:db_persist _masterpage=t1 _mode='create' _invalidate_cache='0' k_page_title='Kachel 1' absatz_text='Erster Absatz & mehr'><cms:if k_error>SEED-ERROR 1 <cms:show k_error /></cms:if><cms:set p1=k_last_insert_id 'global' /></cms:db_persist>
<cms:db_persist _masterpage=t2 _mode='create' _invalidate_cache='0' k_page_title='Kachel 2' zitat_text='Ein Zitat' zitat_autor='Jemand'><cms:if k_error>SEED-ERROR 2 <cms:show k_error /></cms:if><cms:set p2=k_last_insert_id 'global' /></cms:db_persist>
<cms:capture into='tiles' is_json='1'>[{"pid":"<cms:show p1 />"},{"pid":"<cms:show p2 />"}]</cms:capture>
<cms:db_persist _masterpage=tpl _mode='create' _invalidate_cache='0' k_page_title='Mit Kacheln' k_page_name='kacheln' k_publish_date='2026-01-01 08:00:00' kind='video' video_url='http://example.org/v' text_note='nur bei Text' links='L' rechts='R' inhalt=tiles><cms:if k_error>SEED-ERROR 3 <cms:show k_error /></cms:if></cms:db_persist>
<cms:db_persist _masterpage=tpl _mode='create' _invalidate_cache='0' k_page_title='Nur Text' k_page_name='text' k_publish_date='2026-01-02 08:00:00' kind='text' video_url='http://example.org/ignoriert' text_note='eine Notiz'><cms:if k_error>SEED-ERROR 4 <cms:show k_error /></cms:if></cms:db_persist>
</cms:if>
SEEDED
<?php COUCH::invoke(); ?>
