<?php
/* GUI Plus feature guides. Static examples for someone exploring a new installation.
 * Optional tutorial links belong in the guide footer once the video is published. */
$gpGuides = [
  'bar' => ['bars','Menu bar','Rearrange tabs, hide the ones you don’t use and customise the toolbar.',
    'Rearrange the tabs on your Unraid menu bar to keep related pages together. You can also change the spacing to make room for your own shortcuts.',
    'Example of a customised menu bar', [
      'Arrange and hide tabs' => 'Move tabs by dragging them or using the arrows. Hiding a tab takes it off the menu on this server without removing the page. Tabs marked Required stay visible.',
      'Group related tabs' => 'Dividers separate groups of tabs. Compact and Tight spacing fit more on the screen without making the icons smaller.',
      'Combine Settings and Tools' => 'The Management tab puts both sets of controls on one page. You can still use your existing bookmarks or switch back to separate tabs.',
      'Choose your toolbar icons' => 'Rearrange the icons on the right and hide the ones you don’t use. You can add shortcuts to GUI Plus settings and a switch to turn GUI Plus off and on.',
      'Switch themes' => 'Switch between your preferred light and dark themes from the toolbar or let Unraid follow your computer’s appearance. Your browser saves this preference.',
      'Restore the original layout' => 'Reset the tab order and toolbar icons separately. To see the original Unraid interface without losing your layout, switch off GUI Plus in Overview.'
    ]],
  'tabs' => ['bookmark-o','Custom tabs','Open applications, websites and Unraid pages from your own menu tabs.',
    'Add your own tabs alongside Main, Shares and Docker. You can open a favourite application, website or settings page from anywhere in Unraid.',
    'Example of three custom tabs', [
      'Unraid pages' => 'Search for a setting, tool or installed plugin by name to add it to the menu. GUI Plus fills in the tab name and icon for you.',
      'Websites and applications' => 'Open the web interface of an application, another device on your network or a website. You can open it in a new browser tab and keep Unraid open in the first one.',
      'Server shortcuts' => 'Switch between Unraid servers from the menu bar. You can add a status indicator to each shortcut and use Wake-on-LAN to wake a sleeping server.',
      'Commands and scripts' => 'Run a command or script on this server from the menu bar. A countdown gives you time to cancel. You can also choose a page to open afterwards.'
    ]],
  'servers' => ['server','Other servers','Switch between Unraid servers and see which ones are responding.',
    'Put your servers on the same menu so you can switch between them by name. If you only have one server, you can skip this section.',
    'Example of server shortcuts', [
      'Open another server' => 'Add the address you normally use in your browser. GUI Plus can create the shortcut at the same time. Copy your menu to your other servers to put the same shortcuts on each one.',
      'Server status' => 'Highlight the server you’re using in orange and show a coloured dot beside each of your other servers to see which ones are responding.',
      'Use your server name as Dashboard' => 'Once you’ve added this server to the menu, you can click its name to open Dashboard and hide the standard Dashboard tab. If you copy the shortcut to another server, it links back here.',
      'Wake a sleeping server' => 'GUI Plus can send a wake request and wait for the other server to respond. The other machine needs Wake-on-LAN enabled. Both servers usually need to be on the same local network.'
    ]],
  'explore' => ['compass','Explore','See how applications, shares, storage and hardware are connected.',
    'Explore brings together information from several Unraid pages. Start with a share to see which applications point to it, or start with an application to find its folders on your server.',
    'Two containers, one shared folder', [
      'Explore your shares and applications' => 'Open a share to see which containers and virtual machines are configured to use it. From there you can select a container or VM to see which other shares it uses.',
      'Application relationships' => 'Select a container to record which other containers it needs. You can also see which applications rely on it. Review suggestions from Docker templates or add connections you’ve set up inside an application.',
      'Check a public IP address' => 'Select a running container or a Docker bridge in Explore. Choose Check public IP to compare its address with your server’s. Both addresses appear in the results. Select Hide IP details before sharing your screen.',
      'Group related containers' => 'Create a tag from saved relationships to find the group on the Docker page. You can choose which containers to include and add a quick filter. The tag keeps the selection you made when you created it.',
      'Compare Docker path mappings' => 'Compare container paths side by side to see how the same folder on your server is mapped inside different containers.',
      'Check assigned hardware' => 'Open a virtual machine to see its configured virtual disks and devices. You can check assignments without starting the machine.',
      'Check storage usage' => 'Compare storage usage across shares, pools and disks. For shares, switch between File size and Space used to see how much room your files take up on disk. With compression enabled, the files may take up less space than their combined size.',
      'Find something quickly' => 'Search across your server from one place. With the keyboard shortcut enabled, Ctrl + K or Command + K opens quick search from other Unraid pages.',
      'Keep useful items handy' => 'Save favourites in this browser. If you choose to keep a history, you can also return to items you’ve recently explored.'
    ],'Explore uses your Unraid settings to show how applications and storage are linked. Calculating share sizes may spin up disks.'],
  'banners' => ['picture-o','Banners','Personalise the header with your own images, animated banners or rotating favourites.',
    'Change the artwork across the top of Unraid without replacing your original banner. You can give each server a different look so it’s easier to tell them apart.',
    'A few designs from the collection', [
      'Choose or upload an image' => 'Choose whether to load community previews or upload and crop your own artwork. Download a design to My banners to preview it on your header before deciding whether to use it.',
      'Rotate your favourites' => 'Star two or more banners and choose when they change. You can click the banner, change it each time you open a page or set a timer. Shuffle shows each favourite once before repeating.',
      'Skip or pause' => 'With rotation enabled, click the banner to see the next one or hover for two seconds to reveal the arrows. You can pause automatic rotation in this browser tab.',
      'Keep the header readable' => 'Adjust the logo, server name and description. Text colours, shadows and fades help the lettering stand out against light or dark artwork.'
    ],'Switching off banners keeps your selection. Uninstalling GUI Plus removes the library, so keep your originals or download a banner backup first.'],
  'main' => ['hdd-o','Main','See total storage across the array and all your storage pools.',
    'The storage summary on Main shows the total, used and free space across your array and all your storage pools.',
    'Example storage summary above Array Devices', [
      'What’s included' => 'The total includes your mounted array data disks and storage pools, excluding parity drives and the USB boot device.',
      'Disk and pool information' => 'Open Explore directly from Main to see more information about an individual disk or pool.'
    ]],
  'docker' => ['cubes','Docker','Search, filter and organise containers on the existing Docker page.',
    'GUI Plus adds filters above your container list and shortcuts to the Docker menu. You can group related applications and open your favourites from any Unraid page.',
    'Example of the Docker toolbar', [
      'Find a container' => 'Find containers by name, network, LAN port or running state. You can also see which containers start automatically and which have updates available.',
      'Organise with tags' => 'Create your own groups or review suggested categories from Community Applications. A container can have several tags. Open Quick filters to choose which tags appear as buttons above the list. Each button shows how many containers have that tag.',
      'Find related containers' => 'Save your application relationships in Explore, then turn on Show relationships on Docker. The number beside the chain tells you how many containers are linked. Click it to see the group together.',
      'Open a favourite' => 'Choose your favourite containers under Favourites. You can open a running container’s web interface or start and stop a container from any Unraid page.',
      'Check storage and folders' => 'See how much storage Docker uses and compare the folders available to different containers. If Docker uses a directory, the total includes other data on that filesystem.',
      'Connect through Tailscale' => 'When you connect to Unraid through Tailscale, GUI Plus can use your server’s Tailscale address to open supported container WebUIs. GUI Plus leaves custom WebUI addresses and links to containers with their own IP unchanged.',
      'Custom Docker networks' => 'Create a custom bridge network when adding or editing a container. If you recreate your Docker image, your saved templates may still refer to networks you’ve lost. Select Review networks on the Docker page. Stop the affected containers and select Check again. For WireGuard, activate the tunnel in VPN Manager first. GUI Plus uses the saved network and port mappings to recreate the containers. They stay stopped. If an old bridge still uses the subnet, resolve the conflict before reconnecting.'
    ],'Start All and Stop All still affect every container, including those hidden by a filter.'],
  'vms' => ['desktop','Virtual machines','Organise your virtual machines and open their consoles from the VMs menu.',
    'Search and organise your virtual machines on the VMs page. The menu bar gives you quick access to the ones you use most, even when you’re working elsewhere in Unraid.',
    'Example of the VMs favourites menu', [
      'Find a machine' => 'Filter by name, running state or autostart. You can also see which machines have a graphics card or other hardware assigned, even when they’re stopped.',
      'Group related VMs' => 'Organise machines by purpose with your own tags or review suggestions from their operating system templates. Make any tag a quick filter above the list.',
      'Open a favourite' => 'Choose your favourite VMs under Favourites. Start or stop a machine from the menu, or select Console to open a running VM’s virtual display, where available.',
      'VM settings and hardware passthrough' => 'Open VM Manager Settings and System Devices directly from the VMs page when setting up hardware passthrough.'
    ],'Try shutting down the VM normally first, as using Force stop can cause you to lose unsaved work.'],
  'shares' => ['folder-open-o','Shares','Find shares by name or storage location and see more detail about each pool.',
    'When you create or edit a share, you can compare free space on the array and each pool before choosing primary and secondary storage.',
    'Example storage choices when adding a share', [
      'Find shares on a pool' => 'Find shares that use a particular pool for primary or secondary storage. You can also filter shares by their SMB and NFS export settings.',
      'Compare storage choices' => 'See the drive type, filesystem and storage usage alongside each choice. Depending on the share’s settings, it may only have access to part of that space.',
      'Group related shares' => 'Tags let you group shares by purpose even when they use different pools. Choose a tag as a quick filter to bring that group up with one click.',
      'See where your files are stored' => 'Open a share in Explore to see which containers and virtual machines are configured to use it. The latest size calculation shows how much space the share uses on each disk and pool.'
    ]],
  'plugins' => ['puzzle-piece','Plugins','Find installed plugins by name, author, tag or update status.',
    'GUI Plus adds search and filters to Installed Plugins. You can narrow the list to a particular group while keeping Unraid’s existing plugin controls.',
    'Example of the Plugins toolbar', [
      'Check for updates' => 'See which plugins had updates available when Unraid last checked. You can narrow the list further by name or author.',
      'Organise your plugins' => 'Create tags for groups such as Storage or Monitoring, or review suggestions from Community Applications. Add a quick filter above the list to see just the plugins in that group.'
    ],'Before removing plugins, clear any filters so you can see everything you’ve selected for removal.'],
  'share' => ['exchange','Import, export & sync','Copy shortcuts and menu layouts without setting them up again.',
    'Save your custom tabs, server shortcuts and menu layout to a file for later or copy them directly to another Unraid server.',
    'Two ways to copy settings', [
      'Export and import a file' => 'Choose which tabs, servers and menu settings to download. A server shortcut includes its server details. Review each entry before importing. Check commands on the receiving server before showing them on the menu.',
      'Copy directly to another server' => 'Sync sends your selection to a server running GUI Plus. For this to work, the two servers need a trusted SSH connection using a key for the root account. If you haven’t set that up, use an export file instead.',
      'Merge or replace' => 'Merge adds new entries and updates matching ones, keeping the rest. Replace removes tabs and servers on the destination that aren’t in your selection. If you’re unsure, choose Merge.',
      'What stays on this server' => 'Each server keeps its own tags, banners and favourites for Docker and VMs. To back up your banner library, download it separately from My banners.'
    ],'Before using Replace, check which server you’re updating and export its current settings in case you need them later.']
];
function gp_guide_text(string $text): string {return htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
// Non-interactive illustrations. No server inventory or measurement requests.
function gp_guide_favourites(bool $vm): void {
  $tab=$vm?'VMs':'Docker'; ?>
  <div class="gp-fav-example">
    <div class="gp-fav-menu">
      <div class="gp-fav-heading"><?=$tab?> <i class="fa fa-caret-down" aria-hidden="true"></i></div>
      <div class="gp-fav-items">
        <div><i class="gp-dot online" role="img" aria-label="Running"></i><strong><?=$vm?'Desktop':'Media server'?></strong><span><?=$vm?'Console':'WebUI'?></span><span>Stop</span></div>
        <div><i class="gp-dot gp-stopped" role="img" aria-label="Stopped"></i><strong><?=$vm?'Test VM':'Backup'?></strong><span>Start</span></div>
      </div>
    </div>
    <p>The <?=$tab?> tab opens the full list. The <i class="fa fa-caret-down" aria-hidden="true"></i> arrow beside it opens your favourites.</p>
  </div>
<?php }
function gp_guide_storage(): void {
  $shares=['Video projects'=>[8,'#ab39ce'],'Backups'=>[5,'#cd3e92'],'Gaming'=>[3,'#4ecfa9'],'Photos'=>[2,'#34b6d3'],'Music'=>[1,'#ed8667'],'Other shares'=>[1,'#9296a4']];
  $total=array_sum(array_column($shares,0));$start=0;$stops=[];
  foreach($shares as [$size,$colour]){
    $end=$start+100*$size/$total;$stops[]="$colour $start% $end%";$start=$end;
  } ?>
  <figure class="gp-example gp-storage-sample">
    <figcaption>Example storage breakdown by share</figcaption>
    <div class="gp-sample-usage">
      <div class="gp-sample-donut" style="--gp-slices:conic-gradient(<?=implode(',',$stops)?>)"><span><b><?=$total?> TB</b>Space used</span></div>
      <div class="gp-sample-key"><?php foreach($shares as $name=>[$size,$colour]): ?>
        <div><i style="background:<?=$colour?>" aria-hidden="true"></i><strong><?=$name?></strong><span><?=$size?> TB</span><span><?=100*$size/$total?>%</span></div>
      <?php endforeach; ?></div>
    </div>
  </figure>
<?php }
function gp_guide_example(string $key,string $caption): void { ?>
  <figure class="gp-example gp-example-<?=$key?>">
    <figcaption><?=gp_guide_text($caption)?></figcaption>
    <?php if(in_array($key,['bar','tabs','servers'],true)): ?>
      <div class="gp-example-line gp-sample-menu" role="group" aria-label="Example menu excerpt">
        <?php if($key==='servers'): ?><span class="gp-here">Tower</span><span>Backup <i class="gp-dot online"></i></span><span>Studio <i class="gp-dot"></i></span><i class="gp-rule"></i><?php else: ?><span class="gp-menu-context">Dashboard</span><?php endif; ?>
        <span class="gp-menu-main">Main</span><span class="gp-menu-context">Shares</span>
        <?php if($key==='tabs'): ?><span class="gp-custom">Media</span><span class="gp-custom">Home</span><span class="gp-custom">Backup</span><?php endif; ?>
        <i class="gp-rule"></i><span>Docker</span><span>VMs</span><i class="gp-rule"></i><span>Management</span><span class="gp-menu-plugins">Plugins</span>
        <?php if($key==='bar'): ?><div class="gp-example-icons" aria-hidden="true"><i class="fa fa-sliders"></i><i class="fa fa-sun-o"></i><i class="fa fa-terminal"></i><i class="fa fa-toggle-on"></i></div><?php endif; ?>
      </div>
      <p><?=gp_guide_text(match($key){'bar'=>'Dividers group Docker and VMs together. Management replaces Settings and Tools.','tabs'=>'Media and Home open applications. Backup opens another Unraid server. You choose the names and where they appear.','servers'=>'Tower is the current server. Backup responded to the last check. Studio didn’t respond and has wake enabled.'})?></p>
    <?php elseif($key==='explore'): ?>
      <div class="gp-map"><div><i class="fa fa-folder-open-o"></i> Media share <code>/mnt/user/media</code></div><div><i class="fa fa-cube"></i> Media server <code>/videos</code></div><div><i class="fa fa-cube"></i> Video editor <code>/footage</code></div></div>
      <p>Both containers point to the same folder on your server. Each sees it under a different name.</p>
    <?php elseif($key==='banners'): ?>
      <div class="gp-sample-list"><div><strong>My banners</strong><span>Upload your own artwork</span></div><div><strong>Community banners</strong><span>Choose which images to download</span></div></div>
    <?php elseif($key==='main'): ?>
      <div class="gp-example-line gp-capacity"><strong>Server storage (array and pools)</strong><span>Total <b>12 TB</b></span><span>Used <b>8 TB</b></span><span>Free <b>4 TB</b></span><div class="gp-meter">67%</div></div>
    <?php elseif($key==='shares'): ?>
      <?php foreach([['Array','HDD','24 TB','8 TB',67],['Cache pool','SSD','2 TB','1.5 TB',25],['Fast pool','NVMe','4 TB','2 TB',50]] as [$name,$media,$size,$free,$used]): ?>
        <div class="gp-storage-option"><strong><?=$name?></strong><span><?=$media?></span><span><?=$size?> total</span><span><?=$free?> free</span><div class="gp-meter" style="--gp-fill:<?=$used?>%"><?=$used?>% used</div></div>
      <?php endforeach; ?>
    <?php elseif($key==='vms'): gp_guide_favourites(true); ?>
    <?php elseif($key==='share'): ?>
      <div class="gp-sample-list"><div><strong><i class="fa fa-file-text-o"></i> File</strong><span>Download export</span><span>Import when needed</span></div><div><strong><i class="fa fa-exchange"></i> Direct sync</strong><span>Choose a server</span><span>Transfer over SSH</span></div></div>
    <?php else: $docker=$key==='docker'; ?>
      <div class="gp-example-line gp-filters"><span><i class="fa fa-search"></i> Search <?=$docker?'containers':'plugins'?></span><?php foreach($docker?['Tags','State','Network']:['Tags','Author','Updates'] as $filter): ?><span><?=$filter?> <i class="fa fa-angle-down"></i></span><?php endforeach; ?></div>
      <div class="gp-example-line gp-chips"><?php foreach($docker?['All 24','Media 8','Downloads 5','Backup 3','Untagged 7']:['All 12','Storage 5','Monitoring 3','Untagged 4'] as $chip): ?><span><?=$chip?></span><?php endforeach; ?></div>
    <?php endif; ?>
  </figure>
  <?php if($key==='docker'): ?>
    <figure class="gp-example"><figcaption>Example of the Docker favourites menu</figcaption><?php gp_guide_favourites(false); ?></figure>
  <?php elseif($key==='explore'): gp_guide_storage(); endif; ?>
<?php }
function gp_render_guides(array $guides,bool $enabled): void {
  foreach($guides as $key=>$guide):
    [$icon,$title,$summary,$intro,$caption,$topics]=$guide;$note=$guide[6]??'';
    $configure=match($key){'share'=>'Open transfer settings','tabs'=>'Manage custom tabs','servers'=>'Manage server shortcuts','docker'=>'Configure Docker enhancements','vms'=>'Configure VM enhancements','main'=>'Configure Main enhancements','shares'=>'Configure Shares enhancements','plugins'=>'Configure plugin filters',default=>'Configure '.$title}; ?>
    <article class="gp-guide" data-guide="<?=$key?>" aria-labelledby="gp-guide-<?=$key?>" hidden>
      <a href="#overview" class="localURL gp-guide-back" data-overview-link="overview"><i class="fa fa-arrow-left" aria-hidden="true"></i> Back to Overview</a>
      <h2 id="gp-guide-<?=$key?>" tabindex="-1"><i class="fa fa-<?=$icon?>" aria-hidden="true"></i> <?=gp_guide_text($title)?></h2>
      <p class="gp-guide-intro"><?=gp_guide_text($intro)?></p>
      <?php gp_guide_example($key,$caption); ?>
      <div class="gp-guide-topics"><?php foreach($topics as $name=>$body): ?>
        <div><h3><?=gp_guide_text($name)?></h3><p><?=gp_guide_text($body)?></p></div>
      <?php endforeach; ?></div>
      <?php if($note): ?><div class="gui-inline-note"><i class="fa fa-info-circle" aria-hidden="true"></i><span><?=gp_guide_text($note)?></span></div><?php endif; ?>
      <div class="gp-guide-actions">
        <?php if($key==='explore'&&$enabled): ?><a class="localURL gp-open-explore" href="/GPExplore" target="_blank" rel="noopener">Open Explore <i class="fa fa-external-link" aria-hidden="true"></i></a><?php endif; ?>
        <a class="localURL gp-guide-config" href="#<?=$key?>" data-overview-link="<?=$key?>"><?=gp_guide_text($configure)?> <i class="fa fa-arrow-right" aria-hidden="true"></i></a>
      </div>
    </article>
  <?php endforeach;
}
