<?php require_once( 'couch/cms.php' ); ?>
<cms:template title='Corpus' clonable='1' commentable='1'>
    <cms:folder name='tiere' title='Tiere'>
        <cms:folder name='hunde' title='Hunde' />
    </cms:folder>
    <cms:folder name='pflanzen' title='Pflanzen' />
    <cms:editable name='intro' type='text' />
    <cms:editable name='body' type='richtext' />
    <cms:editable name='price' type='text' search_type='integer' />
    <cms:editable name='tags' type='checkbox' opt_values='Rot=red | Blau=blue | Gruen=green' />
    <cms:editable name='rel' type='relation' masterpage='news.php' />
    <cms:repeatable name='rows'>
        <cms:editable name='label' type='text' />
        <cms:editable name='amount' type='text' />
    </cms:repeatable>
</cms:template>
<cms:if k_is_page>PAGE <cms:show k_page_name />
    <cms:form method='post' anchor='0'>
        <cms:if k_success><cms:process_comment /><cms:if k_process_comment_error>COMMENT-FAILED <cms:show k_process_comment_error /></cms:if></cms:if>
        <cms:input type='text' name='k_author' /><cms:input type='text' name='k_email' /><cms:input type='textarea' name='k_comment' />
    </cms:form>
<cms:else />LIST</cms:if>
<?php COUCH::invoke(); ?>
