<?php

require_once(dirname(__FILE__) . "/../../php/cache.php");
require_once(__DIR__ . "/trackerurl.php");
require_once(__DIR__ . "/suppression.php");

class rRetrackers
{
    public $hash = "retrackers.dat";
    public $modified = false;
    public $list = [];
    public $todelete = [];
    public $suppress = 0;
    public $tosuppress = [];
    // Raised by each save that changes the patterns in effect: a download
    // whose check mark holds another number is read again by a page load.
    public $suppressCheck = 0;
    public $dontAddPrivate = 1;
    public $addToBegin = 0;
    // Set from the first enable until Off has restored every owned flag.
    // Private, so get() does not send it to the browser.
    private $suppressionConfigured = false;

    public static function load($create = true)
    {
        $cache = new rCache('', $create);
        $rt = new rRetrackers();
        $cache->get($rt);
        if (!isset($rt->todelete)) {
            $rt->todelete = [];
        }
        return($rt);
    }
    public function store($previous = null)
    {
        $cache = new rCache();
        return($cache->set($this, $previous));
    }
    public function merge($newer, $previous)
    {
        // Never overwrite suppression state that changed after this load.
        return($newer->suppressionState() === $previous);
    }
    public function set($body = null, &$failure = null)
    {
        $form = self::parseForm($body, $failure);
        return($form !== false && $this->saveForm($form, $failure));
    }
    public static function parseForm($body, &$failure)
    {
        $failure = null;
        if ($body === null) {
            $body = file_get_contents("php://input");
        }
        if (!is_string($body)) {
            $failure = 'settings-body-unreadable';
            return(false);
        }
        $list = $deletions = $patterns = $trackers = $flags = [];
        foreach (explode('&', $body) as $var) {
            // This ordered format uses repeated tracker fields and literal '+'.
            $parts = explode('=', $var, 2);
            $key = $parts[0];
            $value = isset($parts[1]) ? rawurldecode($parts[1]) : '';
            if ($key === 'dont_private' || $key === 'add_begin' || $key === 'suppress') {
                if ($value !== '0' && $value !== '1') {
                    $failure = $key . ': invalid-boolean';
                } else {
                    $flags[$key] = (int) $value;
                }
            } elseif ($key === 'todelete') {
                $value = trim($value);
                if ($value === '') {
                    $failure = 'todelete[' . (count($deletions) + 1) . ']: empty-deletion-pattern';
                } else {
                    $deletions[] = $value;
                }
            } elseif ($key === 'tosuppress') {
                $patterns[] = trim($value);
            } elseif ($key === 'tracker') {
                $value = RetrackersTrackerURL::normalize($value);
                if ($value !== '') {
                    $reason = RetrackersTrackerURL::additionFailure($value);
                    if ($reason !== null) {
                        $failure = 'tracker[' . (count($list) + 1) . '][' . (count($trackers) + 1) . ']: ' . $reason;
                    } else {
                        $trackers[] = $value;
                    }
                } elseif (count($trackers)) {
                    $list[] = $trackers;
                    $trackers = [];
                }
            }
            if ($failure !== null) {
                return(false);
            }
        }
        if (count($trackers)) {
            $list[] = $trackers;
        }
        if (isset($flags['suppress']) && !RetrackersSuppression::validPatterns($patterns)) {
            $failure = 'tosuppress: invalid-patterns';
            return(false);
        }
        return(['list' => $list, 'deletions' => $deletions, 'patterns' => $patterns, 'flags' => $flags]);
    }
    public function saveForm(array $form, &$failure)
    {
        ['list' => $list, 'deletions' => $deletions, 'patterns' => $patterns, 'flags' => $flags] = $form;
        $suppressionBefore = $this->suppressionState();
        $previous = [$this->list, $this->todelete, $this->dontAddPrivate, $this->addToBegin,
            $this->suppress, $this->tosuppress, $this->suppressionConfigured, $this->suppressCheck];
        $this->list = $list;
        $this->todelete = $deletions;
        $this->dontAddPrivate = $flags['dont_private'] ?? 0;
        $this->addToBegin = $flags['add_begin'] ?? $this->addToBegin;
        if ($this->changesSuppression($form)) {
            // Stored with the form, so that no download is taken as checked
            // under it until a pass or the insert hook has applied it.
            $this->suppressCheck++;
        }
        if (isset($flags['suppress'])) {
            $this->suppressionConfigured = $this->hasSuppressionSettings($form);
            $this->suppress = $flags['suppress'];
            $this->tosuppress = $patterns;
        }
        if (!$this->store($suppressionBefore)) {
            list($this->list, $this->todelete, $this->dontAddPrivate, $this->addToBegin,
                $this->suppress, $this->tosuppress, $this->suppressionConfigured, $this->suppressCheck) = $previous;
            $failure = 'settings-store-failed';
            return(false);
        }
        return(true);
    }
    public function hasSuppressionSettings($form = null)
    {
        return($this->suppressionConfigured || $this->suppressionPatterns() !== []
            || (($form['flags']['suppress'] ?? 0) === 1 && $form['patterns'] !== []));
    }
    // Whether storing this form changes the patterns the daemon applies.
    public function changesSuppression(array $form)
    {
        return(isset($form['flags']['suppress']) && RetrackersSuppression::activePatterns((object) [
            'suppress' => $form['flags']['suppress'], 'tosuppress' => $form['patterns'],
        ]) !== $this->suppressionPatterns());
    }
    public function suppressionPatterns()
    {
        return(RetrackersSuppression::activePatterns($this));
    }
    // Off has restored every owned flag: this profile needs no suppression
    // lock or refresh until suppression is enabled again.
    public function clearSuppressionPending()
    {
        $previous = $this->suppressionState();
        $this->suppressionConfigured = false;
        if (!$this->store($previous)) {
            $this->suppressionConfigured = true;
            return(false);
        }
        return(true);
    }
    public function get()
    {
        return("theWebUI.retrackers = " . JSON::safeEncode($this) . ";\n");
    }
    private function suppressionState()
    {
        return([$this->suppress, $this->tosuppress, $this->suppressionConfigured, $this->suppressCheck]);
    }
}
