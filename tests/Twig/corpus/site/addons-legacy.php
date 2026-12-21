<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='Addons' clonable='1'>
    <cms:editable name='kind' label='Art' type='dropdown' opt_values='Text=text | Video=video' />
    <cms:func _into='only_video' kind=''><cms:if kind=='video'>show<cms:else />hide</cms:if></cms:func>
    <cms:editable name='video_url' label='Video' type='text' not_active=only_video />
    <cms:func _into='only_text' kind=''><cms:if kind=='video'>hide<cms:else />show</cms:if><cms:alt_js>return ( kind=='video' ) ? 1 : 0;</cms:alt_js></cms:func>
    <cms:editable name='text_note' label='Notiz' type='text' not_active=only_text />
    <cms:editable name='zeile' type='row'>
        <cms:editable name='links' type='text' class='col-md-6' />
        <cms:editable name='rechts' type='text' class='col-md-6' />
    </cms:editable>
    <cms:mosaic name='inhalt' label='Inhalt'>
        <cms:tile name='absatz' label='Absatz'>
            <cms:editable name='absatz_text' label='Text' type='textarea' />
        </cms:tile>
        <cms:tile name='zitat' label='Zitat'>
            <cms:editable name='zitat_text' label='Zitat' type='text' />
            <cms:editable name='zitat_autor' label='Autor' type='text' />
        </cms:tile>
    </cms:mosaic>
    <cms:globals>
        <cms:editable name='site_claim' label='Claim' type='text'>Der Claim</cms:editable>
        <cms:editable name='site_footer' label='Fuss' type='textarea' />
    </cms:globals>
    <cms:editable name='datei' label='Datei' type='securefile' />
</cms:template>
<cms:if k_is_page>PAGE <cms:show k_page_name /> kind=<cms:show kind /> video=<cms:show video_url />;
MOSAIC=[<cms:show_mosaic 'inhalt'><cms:show k_tile_name />:<cms:if k_tile_name=='absatz'><cms:show absatz_text /><cms:else /><cms:show zitat_text /> (<cms:show zitat_autor />)</cms:if>;</cms:show_mosaic>]
SECURE=[<cms:show_securefile 'datei'><cms:show file_name /></cms:show_securefile>]
<cms:else />LIST</cms:if>
GLOBAL=[<cms:get_global 'site_claim' />|<cms:show_globals><cms:show site_claim /></cms:show_globals>]
<?php COUCH::invoke(); ?>
