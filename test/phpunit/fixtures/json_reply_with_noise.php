<?php

/**
 * Run json_reply() outside PHPUnit, after some output already went to a
 * buffer (a PHP notice, a stray echo): the response must be the JSON alone.
 * Executed in a separate process by JsonReplyOutputTest.
 */

namespace SmartAuth\Api {
    class RouteController
    {
        public static function hasLoggedRequest()
        {
            return true;
        }

        public static function insertLogs($keyid, $status, $message = '', $entity = 0, $element = '')
        {
        }
    }
}

namespace {
    function dol_syslog($message, $level = 0)
    {
    }

    require __DIR__ . '/../../../api/tools.php';

    ob_start();
    echo "Notice: something went wrong\n";
    json_reply(array('status' => 'ok'), 200);
}
