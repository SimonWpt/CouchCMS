<?php
require_once( 'couch/cms.php' );
header( 'X-Cs-Info: 1' ); // a page file with code of its own in front of the template
?>
<cms:template title='Info'>
    <cms:editable name='hinweis' type='text' />
</cms:template>
<!DOCTYPE html>
<html lang="de">
<cms:embed 'cs/fe/head.html' />
<body>
<cms:embed 'cs/func/header.html' />
<cms:call 'header' />
<cms:embed 'cs-old/note.html' text='Hallo & willkommen' />
<p class="count"><cms:pages masterpage='cs-shop.php' count_only='1' /> Artikel, der neueste: <cms:pages masterpage='cs-shop.php' limit='1'><cms:show k_page_title /></cms:pages></p>
<cms:embed 'cs/fe/footer.html' />
</body>
</html>
<?php COUCH::invoke(); ?>
