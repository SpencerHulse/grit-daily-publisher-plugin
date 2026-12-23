<?php
namespace GritDailyConnector;
defined('ABSPATH') || exit;

$addressFile=__DIR__.'/link-address.php';
if (!function_exists('GritDailyLink\link_address'))
    require_once is_readable($addressFile)?$addressFile:dirname(__DIR__).'/shared/link-address.php';

// Use WordPress token boundaries so comments, nested markup and unrelated
// attributes survive byte for byte. Unwrap only complete anchor pairs.
final class LinkEditor extends \WP_HTML_Tag_Processor {
    public function span() {
        if (!$this->set_bookmark('edge')) return null;
        return $this->bookmarks['edge'] ?? null;
    }
}

function repair_link(\WP_REST_Request $request) {
    global $wpdb;
    $id=(int)$request['id'];
    $data=$request->get_json_params();
    $action=$data['operation'] ?? '';
    $url=$data['url'] ?? '';
    $new=$data['replacement'] ?? '';
    if (!is_string($url) || !$url || !in_array($action,['preview','remove','replace'],true))
        return delivery_error('grit_link_invalid','Invalid link request.',400);
    if ($action==='replace' && (!is_string($new) || strlen($new)>2048 || !filter_var($new,FILTER_VALIDATE_URL) ||
        !preg_match('~^https?://~i',$new) || wp_parse_url($new,PHP_URL_USER)!==null || str_contains($new,'\\')))
        return delivery_error('grit_link_invalid','Enter a valid URL.',400);
    $lock='grit-post-'.substr(hash('sha256',$wpdb->posts.':'.$id),0,48);
    if (!lock_delivery($lock)) return delivery_error('grit_post_busy','Update underway.',409);
    try {
        clean_post_cache($id);
        $post=get_post($id);
        if (!$post || $post->post_type!=='post' || $post->post_status!=='publish' || $post->post_password!=='' ||
            !current_user_can('publish_posts') || !current_user_can('edit_post',$id))
            return delivery_error('grit_link_unavailable','Article unavailable.',409);
        $html=$post->post_content;
        $base=get_permalink($id);
        $version=hash('sha256',$id."\0".$base."\0".$html);
        if ($action!=='preview' && ($data['version'] ?? '')!==$version)
            return delivery_error('grit_remote_changed','Review the current article.',409);
        if ($action==='replace' && \GritDailyLink\link_address($new,$base)===$url)
            return delivery_error('grit_link_invalid','Choose a different URL.',400);
        $parser=new LinkEditor($html);
        $matches=$spans=[];
        $open=null;
        while ($parser->next_tag(['tag_name'=>'A','tag_closers'=>'visit'])) {
            if ($parser->is_tag_closer()) {
                if ($open) {
                    $spans[]=$open;
                    $spans[]=$parser->span();
                    $open=null;
                }
                continue;
            }
            if ($open) break;
            $href=$parser->get_attribute('href');
            if (!is_string($href) || \GritDailyLink\link_address($href,$base)!==$url) continue;
            $matches[]=$href;
            if ($action==='replace') $parser->set_attribute('href',$new);
            else {
                $open=$parser->span();
                if (!$open) return delivery_error('grit_link_markup','Cannot locate anchor.',409);
            }
        }
        if ($open || !$matches || in_array(null,$spans,true))
            return delivery_error('grit_link_markup','Link unavailable or malformed.',409);
        if ($action==='preview') return ['version'=>$version,'count'=>count($matches),'urls'=>array_values(array_unique($matches))];
        if ($action==='remove') {
            $content=$html;
            foreach (array_reverse($spans) as $span) $content=substr_replace($content,'',$span->start,$span->length);
        } else $content=$parser->get_updated_html();
        if ($content===$html || $wpdb->get_var($wpdb->prepare("SELECT post_content FROM $wpdb->posts WHERE ID=%d AND post_status='publish' AND post_password=''",$id))!==$html)
            return delivery_error('grit_remote_changed','Review the current article.',409);
        $saved=wp_update_post(wp_slash(['ID'=>$id,'post_content'=>$content]),true);
        if (is_wp_error($saved) || !$saved || get_post_field('post_content',$id,'raw')!==$content)
            return delivery_error('grit_link_save','Check the saved article.',409);
        return ['id'=>$id,'count'=>count($matches),'url'=>$base,'slug'=>$post->post_name,
            'status'=>'publish','links'=>\GritDailyLibrary\article_links($content)];
    } finally {
        unlock_delivery($lock);
    }
}
