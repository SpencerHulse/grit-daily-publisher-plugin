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

// The dashboard stores only changed spans. Authenticate them on the outlet
// and require the exact post-edit version before applying any inverse edits.
function link_receipt(int $id,string $base,string $content,array $inverse): string {
    $payload=base64_encode(wp_json_encode([hash('sha256',$id."\0".$base."\0".$content),$inverse]));
    return hash_hmac('sha256',$payload,wp_salt('auth')).'.'.$payload;
}

function restore_link(string $receipt,string $version,string $html) {
    [$signature,$payload]=array_pad(explode('.',$receipt,2),2,'');
    if (!hash_equals(hash_hmac('sha256',$payload,wp_salt('auth')),$signature)) return false;
    [$expected,$changes]=json_decode(base64_decode($payload),true);
    if (!hash_equals($expected,$version)) return false;
    foreach (array_reverse($changes) as [$start,$length,$original])
        $html=substr_replace($html,$original,$start,$length);
    return $html;
}

// Find a single eligible text span and keep scanning for existing links.
// Never render the post or modify a heading, shortcode, caption or embed.
function insertion_span(string $html,string $base,string $url,string $anchor) {
    $address=\GritDailyLink\link_address($url,$base);
    if (!$address || $address===\GritDailyLink\link_address($base,$base) ||
        !preg_match('~^https?://~i',$url) || !filter_var($url,FILTER_VALIDATE_URL) ||
        wp_parse_url($url,PHP_URL_USER)!==null || strlen($anchor)<2 || strlen($anchor)>160 ||
        preg_match('/[<>\[\]\r\n]/',$anchor)) return false;
    $parser=new LinkEditor($html);
    $protected=['A','CODE','PRE','FIGURE','FIGCAPTION','SCRIPT','STYLE','TEXTAREA','H1','H2','H3','H4','H5','H6','SVG','BUTTON','IFRAME'];
    $skip=[];
    $match=false;
    $pattern='~(?<![\pL\pN])'.preg_quote($anchor,'~').'(?![\pL\pN])~u';
    while ($parser->next_token()) {
        if ($parser->get_token_type()==='#tag') {
            $tag=$parser->get_tag();
            if ($tag==='A' && !$parser->is_tag_closer()) {
                $href=$parser->get_attribute('href');
                if (is_string($href) && \GritDailyLink\link_address($href,$base)===$address) return false;
            }
            if (in_array($tag,$protected,true)) {
                if ($parser->is_tag_closer()) unset($skip[$tag]);
                else $skip[$tag]=true;
            }
            continue;
        }
        if ($skip || $match || $parser->get_token_type()!=='#text') continue;
        $span=$parser->span();
        if (!$span) continue;
        $text=substr($html,$span->start,$span->length);
        if (preg_match('~https?:|\[|\]~i',$text) || !preg_match($pattern,$text,$found,PREG_OFFSET_CAPTURE)) continue;
        $match=[$span->start+$found[0][1],strlen($anchor),'<a href="'.esc_url($url).'">'.$anchor.'</a>'];
    }
    return $match;
}

function repair_link(\WP_REST_Request $request) {
    global $wpdb;
    $id=(int)$request['id'];
    $data=$request->get_json_params();
    $action=$data['operation'] ?? '';
    $url=$data['url'] ?? '';
    $new=$data['replacement'] ?? '';
    if (!is_string($url) || !$url || !in_array($action,['preview','remove','replace','undo','insert'],true))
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
        if (!in_array($action,['preview','undo','insert'],true) && ($data['version'] ?? '')!==$version)
            return delivery_error('grit_remote_changed','Review the current article.',409);
        if ($action==='replace' && \GritDailyLink\link_address($new,$base)===$url)
            return delivery_error('grit_link_invalid','Choose a different URL.',400);
        $inverse=[];
        if ($action==='undo') {
            $content=restore_link((string)($data['receipt'] ?? ''),$version,$html);
            if ($content===false) return delivery_error('grit_remote_changed','Article changed or undo is no longer valid.',409);
            $matches=[1];
        } elseif ($action==='insert') {
            $terms=wp_get_object_terms($id,['category','post_tag'],['fields'=>'names']);
            $check=is_wp_error($terms) || array_intersect(array_map('strtolower',$terms),
                ['sponsored','sponsored content','advertorial','paid content']);
            $anchor=$data['anchor'] ?? '';
            $span=(!$check && is_string($anchor))?insertion_span($html,$base,$url,$anchor):false;
            if (!$span) return delivery_error('grit_link_ineligible','No safe match or already linked.',409);
            $matches=[$anchor];
            $changes=[$span];
        } else {
            $parser=new LinkEditor($html);
            $matches=$changes=[];
            $open=null;
            while ($parser->next_tag(['tag_name'=>'A','tag_closers'=>'visit'])) {
                if ($parser->is_tag_closer()) {
                    if ($open) {
                        $close=$parser->span();
                        if (!$close) break;
                        if ($action==='remove') $changes[]=[$close->start,$close->length,''];
                        $open=null;
                    }
                    continue;
                }
                if ($open) break;
                $href=$parser->get_attribute('href');
                if (!is_string($href) || \GritDailyLink\link_address($href,$base)!==$url) continue;
                $open=$parser->span();
                if (!$open) return delivery_error('grit_link_markup','Cannot locate anchor.',409);
                $matches[]=$href;
                $tag='';
                if ($action==='replace') {
                    $single=new LinkEditor(substr($html,$open->start,$open->length));
                    if (!$single->next_tag('A') || !$single->set_attribute('href',$new))
                        return delivery_error('grit_link_markup','Malformed link.',409);
                    $tag=$single->get_updated_html();
                }
                $changes[]=[$open->start,$open->length,$tag];
            }
            if ($open || !$matches) return delivery_error('grit_link_markup','Link unavailable or malformed.',409);
            if ($action==='preview') return ['version'=>$version,'count'=>count($matches),'urls'=>array_values(array_unique($matches))];
        }
        if ($action!=='undo') {
            $content='';
            $cursor=0;
            foreach ($changes as [$start,$length,$replacement]) {
                $content.=substr($html,$cursor,$start-$cursor);
                $inverse[]=[strlen($content),strlen($replacement),substr($html,$start,$length)];
                $content.=$replacement;
                $cursor=$start+$length;
            }
            $content.=substr($html,$cursor);
        }
        if ($content===$html || $wpdb->get_var($wpdb->prepare("SELECT post_content FROM $wpdb->posts WHERE ID=%d AND post_status='publish' AND post_password=''",$id))!==$html)
            return delivery_error('grit_remote_changed','Review the current article.',409);
        $saved=wp_update_post(wp_slash(['ID'=>$id,'post_content'=>$content]),true);
        if (is_wp_error($saved) || !$saved || get_post_field('post_content',$id,'raw')!==$content)
            return delivery_error('grit_link_save','Check the saved article.',409);
        return ['id'=>$id,'receipt'=>$inverse?link_receipt($id,$base,$content,$inverse):'','count'=>count($matches),'url'=>$base,'slug'=>$post->post_name,
            'status'=>'publish','links'=>\GritDailyLibrary\article_links($content)];
    } finally {
        unlock_delivery($lock);
    }
}
