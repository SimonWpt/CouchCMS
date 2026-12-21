<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='CorpusSeed' />
<cms:set seeded="<cms:pages masterpage='corpus.php' page_name='dackel' show_future_entries='1' count_only='1' />" />
<cms:if k_user_access_level ge '10'><cms:if seeded=='0'>
    <cms:capture into='rows' is_json='1'>[{"label":"Eins","amount":"10"},{"label":"Zwei <b>","amount":"32"}]</cms:capture>
    <cms:set first_news="<cms:pages masterpage='news.php' page_name='erste' ids_only='1' />" />
    <cms:db_persist _masterpage='corpus.php' _mode='create' _invalidate_cache='0' k_page_title='Dackel' k_page_name='dackel' k_publish_date='2026-01-05 08:00:00' k_page_foldername='hunde' intro='Kurz & knapp' body='<p>Ein <em>Dackel</em>.</p><p>Zweiter Absatz mit mehr Text, damit ein Auszug etwas zu kürzen hat.</p>' price='30' tags='red|blue' rows=rows rel=first_news><cms:if k_error>SEED-ERROR dackel <cms:show k_error /></cms:if></cms:db_persist>
    <cms:db_persist _masterpage='corpus.php' _mode='create' _invalidate_cache='0' k_page_title='Pudel' k_page_name='pudel' k_publish_date='2026-02-10 09:30:00' k_page_foldername='hunde' intro='Lockig' body='<p>Ein Pudel.</p>' price='120' tags='green'><cms:if k_error>SEED-ERROR pudel <cms:show k_error /></cms:if></cms:db_persist>
    <cms:db_persist _masterpage='corpus.php' _mode='create' _invalidate_cache='0' k_page_title='Katze' k_page_name='katze' k_publish_date='2026-02-20 10:00:00' k_page_foldername='tiere' intro='Schnurrt' body='<p>Eine Katze.</p>' price='7'><cms:if k_error>SEED-ERROR katze <cms:show k_error /></cms:if></cms:db_persist>
    <cms:db_persist _masterpage='corpus.php' _mode='create' _invalidate_cache='0' k_page_title='Farn' k_page_name='farn' k_publish_date='2026-03-01 11:00:00' k_page_foldername='pflanzen' intro='Grün' body='<p>Ein Farn im Schatten.</p>' price='15' tags='green'><cms:if k_error>SEED-ERROR farn <cms:show k_error /></cms:if></cms:db_persist>

    <cms:db_persist _masterpage='nested.php' _mode='create' _invalidate_cache='0' k_page_title='Firma' k_page_name='firma' k_publish_date='2026-01-01 08:00:00' note='oben'><cms:if k_error>SEED-ERROR firma <cms:show k_error /></cms:if><cms:set firma_id=k_last_insert_id 'global' /></cms:db_persist>
    <cms:db_persist _masterpage='nested.php' _mode='create' _invalidate_cache='0' k_page_title='Team' k_page_name='team' k_publish_date='2026-01-02 08:00:00' k_nested_parent_id=firma_id note='mitte'><cms:if k_error>SEED-ERROR team <cms:show k_error /></cms:if><cms:set team_id=k_last_insert_id 'global' /></cms:db_persist>
    <cms:db_persist _masterpage='nested.php' _mode='create' _invalidate_cache='0' k_page_title='Leitung' k_page_name='leitung' k_publish_date='2026-01-03 08:00:00' k_nested_parent_id=team_id note='unten'><cms:if k_error>SEED-ERROR leitung <cms:show k_error /></cms:if></cms:db_persist>
    <cms:db_persist _masterpage='nested.php' _mode='create' _invalidate_cache='0' k_page_title='Kontakt' k_page_name='kontakt' k_publish_date='2026-01-04 08:00:00' note='oben zwei'><cms:if k_error>SEED-ERROR kontakt <cms:show k_error /></cms:if></cms:db_persist>

    <cms:db_persist _masterpage='products.php' _mode='create' _invalidate_cache='0' k_page_title='Tasse' k_page_name='tasse' k_publish_date='2026-01-01 08:00:00' pp_price='9.50' pp_options='Farbe[Rot | Blau=+1]' pp_requires_shipping='1'><cms:if k_error>SEED-ERROR tasse <cms:show k_error /></cms:if></cms:db_persist>
    <cms:db_persist _masterpage='products.php' _mode='create' _invalidate_cache='0' k_page_title='Karte' k_page_name='karte' k_publish_date='2026-01-02 08:00:00' pp_price='2' pp_requires_shipping='0'><cms:if k_error>SEED-ERROR karte <cms:show k_error /></cms:if></cms:db_persist>
</cms:if></cms:if>
SEEDED=<cms:pages masterpage='corpus.php' show_future_entries='1' count_only='1' />/<cms:pages masterpage='nested.php' show_future_entries='1' count_only='1' />/<cms:pages masterpage='products.php' show_future_entries='1' count_only='1' />
<?php COUCH::invoke(); ?>
