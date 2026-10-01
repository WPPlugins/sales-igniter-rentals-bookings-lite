<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;

class Utility {

    public function init() {

    }

    /**
     * @param Carbon $carbonDateTime
     * @param $quantity
     * @param $type
     * @return mixed|void
     */
    public static function subCarbonInterval($carbonDateTime,$quantity,$type){
        if($type=='days'){
            return $carbonDateTime->subDays($quantity);
        }
        if($type=='hours'){
            return $carbonDateTime->subHours($quantity);
        }
    }

    /**
     * @param Carbon $carbonDateTime
     * @param $quantity
     * @param $type
     * @return mixed|void
     */
    public static function addCarbonInterval($carbonDateTime,$quantity,$type){
        if($type=='days'){
            return $carbonDateTime->addDays($quantity);
        }
        if($type=='hours'){
            return $carbonDateTime->addHours($quantity);
        }
    }

    public static function getUserOrAdminEmail($productid=null) {
        $email = get_option('admin_email');
        $post = get_post($productid);
        $userinfo = $post ? get_userdata($post->post_author) : false;
        $useremail = $userinfo ? $userinfo->user_email : '';
        if(!empty($useremail)){
            $email = $useremail;
        }
        return $email;
    }

}
