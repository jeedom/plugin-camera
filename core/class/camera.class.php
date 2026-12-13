<?php

/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

/* * ***************************Includes********************************* */
require_once __DIR__ . '/../../../../core/php/core.inc.php';
require_once __DIR__ . '/../../3rdparty/ponvif.php';

class camera extends eqLogic {
	/*     * *************************Attributs****************************** */

	public static $_widgetPossibility = array('custom' => true, 'custom::layout' => false);

	/*     * ***********************Methode static*************************** */

	public static function cron5() {
		foreach (eqLogic::byType(__CLASS__) as $eqLogic) {
			$processes = array_merge(system::ps('rtsp-to-hls.sh.*' . $eqLogic->getConfiguration('localApiKey')), system::ps('ffmpeg.*' . $eqLogic->getConfiguration('localApiKey')));
			if (count($processes) == 0) {
				continue;
			}
			if ($eqLogic->getCache('lastStreamCall', '') == '' || $eqLogic->getCache('lastStreamCall') > strtotime('now') || (strtotime('now') - $eqLogic->getCache('lastStreamCall')) > 60) {
				foreach ($processes as $process) {
					system::kill($process['pid']);
				}
				sleep(2);
				shell_exec(system::getCmdSudo() . ' rm -f ' . __DIR__ . '/../../data/' . $eqLogic->getConfiguration('localApiKey') . '.m3u8');
				shell_exec(system::getCmdSudo() . ' rm -f ' . __DIR__ . '/../../data/segments/' . $eqLogic->getConfiguration('localApiKey') . '-*.ts');
			}
		}
	}

	public static function getImgFilePath($_device) {
		$files = ls(dirname(__FILE__) . '/../config/devices', $_device . '_*.{jpg,png}', false, array('files', 'quiet'));
		foreach (ls(dirname(__FILE__) . '/../config/devices', '*', false, array('folders', 'quiet')) as $folder) {
			foreach (ls(dirname(__FILE__) . '/../config/devices/' . $folder, $_device . '{.jpg,.png}', false, array('files', 'quiet')) as $file) {
				$files[] = $folder . $file;
			}
		}
		if (count($files) > 0) {
			return $files[0];
		}
		return false;
	}

	public static function deamon_info() {
		$return = array();
		$return['log'] = '';
		$return['state'] = 'nok';
		$cron = cron::byClassAndFunction(__CLASS__, 'pull');
		if (is_object($cron) && $cron->running()) {
			$return['state'] = 'ok';
		}
		$return['launchable'] = 'ok';
		return $return;
	}

	public static function deamon_start() {
		self::deamon_stop();
		$deamon_info = self::deamon_info();
		if ($deamon_info['launchable'] != 'ok') {
			throw new Exception(__('Veuillez vérifier la configuration', __FILE__));
		}
		$cron = cron::byClassAndFunction(__CLASS__, 'pull');
		if (!is_object($cron)) {
			throw new Exception(__('Tâche cron introuvable', __FILE__));
		}
		$cron->run();
	}

	public static function deamon_stop() {
		$cron = cron::byClassAndFunction(__CLASS__, 'pull');
		if (!is_object($cron)) {
			throw new Exception(__('Tâche cron introuvable', __FILE__));
		}
		$cron->halt();
	}

	public static function pull() {
		static $eqLogics = null;
		if ($eqLogics === null) {
			$eqLogics = self::byType(__CLASS__, true);
		}
		foreach ($eqLogics as $eqLogic) {
			$php_file = dirname(__FILE__) . '/../config/devices/' . $eqLogic->getConfiguration('hasPullFunction', 0);
			if ($eqLogic->getIsEnable() == 0 || !file_exists($php_file)) {
				continue;
			}
			try {
				require_once $php_file;
				$function = str_replace('.', '_', $eqLogic->getConfiguration('device')) . '_update';
				if (function_exists($function)) {
					$function($eqLogic);
				}
			} catch (Exception $e) {
			}
		}
	}

	public static function dependancy_info() {
		$return = array();
		$return['log'] = 'camera_update';
		$return['state'] = 'ok';
		$return['progress_file'] = jeedom::getTmpFolder(__CLASS__) . '/dependance';
		if (exec('which avconv | wc -l') == 0 && exec('which ffmpeg | wc -l') == 0) {
			$return['state'] = 'nok';
		}
		return $return;
	}

	public static function dependancy_install() {
		log::remove(__CLASS__ . '_update');
		return array('script' => dirname(__FILE__) . '/../../resources/install_#stype#.sh ' . jeedom::getTmpFolder(__CLASS__) . '/dependance', 'log' => log::getPathToLog(__CLASS__ . '_update'));
	}

	public static function event() {
		$cmd = cameraCmd::byId(init('id'));
		if (!is_object($cmd)) {
			throw new Exception('Commande ID camera inconnu : ' . init('id'));
		}
		$cmd->event(init('value'));
	}

	public static function interact($_query, $_parameters = array()) {
		$ok = false;
		$files = array();
		$matchs = explode("\n", str_replace('\n', "\n", config::byKey('interact::sentence', __CLASS__)));
		if (count($matchs) == 0) {
			return null;
		}
		$query = strtolower(sanitizeAccent($_query));
		foreach ($matchs as $match) {
			if (preg_match_all('/' . $match . '/', $query)) {
				$ok = true;
			}
		}
		if (!$ok) {
			return null;
		}
		$data = interactQuery::findInQuery('object', $_query);
		if (is_object($data['object'])) {
			foreach ($data['object']->getEqLogic(true, false, __CLASS__) as $camera) {
				try {
					$files[] = $camera->takeSnapshot();
				} catch (Exception $e) {
					log::add(__CLASS__, 'warning', $e->getMessage());
				}
			}
			foreach ($data['object']->getChilds() as $object) {
				foreach ($object->getEqLogic(true, false, __CLASS__) as $camera) {
					try {
						$files[] = $camera->takeSnapshot();
					} catch (Exception $e) {
						log::add(__CLASS__, 'warning', $e->getMessage());
					}
				}
			}
		}
		if (count($files) == 0) {
			return null;
		}
		return array('reply' => 'Ok', 'file' => $files);
	}

	public static function cronHourly() {
		$record_dir = calculPath(config::byKey('recordDir', __CLASS__));
		if (!file_exists($record_dir)) {
			mkdir($record_dir, 0777, true);
		}
		foreach (ls($record_dir, '*') as $dir) {
			$camera  = self::byId(str_replace('/', '', $dir));
			if (!is_object($camera)) {
				shell_exec('rm -rf ' . $record_dir . '/' . $dir);
				continue;
			}
		}
		$max_size = config::byKey('maxSizeRecordDir', __CLASS__) * 1024 * 1024;
		$i = 0;
		$files = array();
		foreach (ls($record_dir, '*') as $dir) {
			foreach (ls($record_dir . '/' . $dir, '*') as $file) {
				$files[filemtime($record_dir . '/' . $dir . $file) . '.' . str_replace('/', '', $dir)] = array(
					'file' => $record_dir . '/' . $dir . $file,
					'datetime' => filemtime($record_dir . '/' . $dir .  $file),
					'filesize' => filesize($record_dir . '/' . $dir .  $file)
				);
			}
		}
		ksort($files);
		$files = array_values($files);
		$dir_size = getDirectorySize($record_dir);
		$i = 0;
		while ($dir_size > $max_size) {
			if (count($files) == 0) {
				throw new Exception(__('Aucun fichier à supprimer alors que le répertoire pèse', __FILE__) . ' ' . $dir_size);
			}
			shell_exec('rm -rf ' . $files[$i]['file']);
			$dir_size -= $files[$i]['filesize'];
			$i++;
			if ($i > 10000) {
				break;
			}
		}
		/** @var camera $camera */
		foreach (camera::byType(__CLASS__) as $camera) {
			try {
				$processes = system::ps('core/php/record.php id=' . $camera->getId());
				foreach ($processes as $process) {
					$duration = shell_exec('ps -p ' . $process['pid'] . ' -o etimes -h');
					if ($duration > $camera->getConfiguration('maxReccordTime', 600)) {
						$camera->stopRecord();
					}
				}
			} catch (Exception $e) {
			}
		}
	}

	public static function cronDaily() {
		foreach (camera::byType(__CLASS__, true) as $camera) {
			try {
				$processes = array_merge(system::ps('ffmpeg.*' . $camera->getConfiguration('localApiKey')), system::ps('rtsp-to-hls.sh.*' . $camera->getConfiguration('localApiKey')));
				foreach ($processes as $process) {
					system::kill($process['pid']);
				}
				sleep(2);
				shell_exec(system::getCmdSudo() . ' rm -f ' . __DIR__ . '/../../data/' . $camera->getConfiguration('localApiKey') . '.m3u8');
				shell_exec(system::getCmdSudo() . ' rm -f ' . __DIR__ . '/../../data/segments/' . $camera->getConfiguration('localApiKey') . '-*.ts');
				$camera->setConfiguration('localApiKey', config::genKey());
				$camera->save();
				$camera->refreshWidget();
			} catch (Exception $e) {
			}
		}
		if (class_exists('mobile') && method_exists('mobile', 'makeTemplateJson')) {
			mobile::makeTemplateJson();
		}
	}

	public static function devicesParameters($_device = '') {
		$return = array();
		foreach (ls(dirname(__FILE__) . '/../config/devices', '*') as $dir) {
			$path = dirname(__FILE__) . '/../config/devices/' . $dir;
			if (!is_dir($path)) {
				continue;
			}
			$files = ls($path, '*.json', false, array('files', 'quiet'));
			foreach ($files as $file) {
				try {
					$content = is_json(file_get_contents($path . '/' . $file), false);
					if ($content != false) {
						$return[str_replace('.json', '', $file)] = $content;
					}
				} catch (Exception $e) {
				}
			}
		}
		if (isset($_device) && $_device != '') {
			if (isset($return[$_device])) {
				return $return[$_device];
			}
			return array();
		}
		return $return;
	}

	public static function deadCmd() {
		$return = array();
		foreach (eqLogic::byType(__CLASS__) as $camera) {
			if ($camera->getConfiguration('commandOn') != '' && strpos($camera->getConfiguration('commandOn'), '#') !== false) {
				if (!cmd::byId(str_replace('#', '', $camera->getConfiguration('commandOn')))) {
					$return[] = array('detail' => 'Camera ' . $camera->getHumanName(), 'help' => 'Commande On', 'who' => $camera->getConfiguration('commandOn'));
				}
			}
			if ($camera->getConfiguration('commandOff') != '' && strpos($camera->getConfiguration('commandOff'), '#') !== false) {
				if (!cmd::byId(str_replace('#', '', $camera->getConfiguration('commandOn')))) {
					$return[] = array('detail' => 'Camera ' . $camera->getHumanName(), 'help' => 'Commande Off', 'who' => $camera->getConfiguration('commandOff'));
				}
			}
		}
		return $return;
	}

	public static function discoverCam() {
		$return = array();
		$deviceService = null;
		$onvif = new Ponvif();
		$onvif->setDiscoveryTimeout(10);
		$result = $onvif->discover();
		log::add(__CLASS__, 'debug', 'discoverCam -> ' . json_encode($result));
		if (count($result) > 0) {
			foreach ($result as $cam) {
				$xaddr = explode(" ",trim($cam['XAddrs']));
				foreach ($xaddr as $_url) {
					// We are looking for the IPv4 URL that points to the standard device_service.
					if (strpos($_url, 'device_service') !== false && strpos($_url, '[') === false) {
						$deviceService = $_url;
						break;
					}
				}
				// If no IPv4 is found, we take the first one available.
				if (!$deviceService) { 
					if (!empty($xaddr)) {
						$deviceService = $xaddr[0];
					} else {
						// If no address is found, the camera is ignored.
						continue;
					}
				}
				$url = parse_url($deviceService);
				$onvif_port = $url['port'] ?? ($url['scheme'] === 'https' ? 443 : 80);
				$return[] = array(
					'protocole' => $url['scheme'],
					'ip' => $url['host'],
					'onvif_port' => $onvif_port,
					'type' => $cam['Types'],
					'discover' => 'onvif',
					'urn' => $cam['EndpointReference']['Address'],
					'serviceUri' => $deviceService,
					'exist' => false,
				);
			}
		}
		$cameras = self::byType(__CLASS__);
		foreach ($return as &$cam) {
			foreach ($cameras as $camera) {
				if ($cam['ip'] == $camera->getConfiguration('ip')) {
					$cam['exist'] = true;
					break;
				}
			}
		}
		usort($return, function ($a, $b) {
			return $a['exist'] <=> $b['exist'];
		});
		return $return;
	}

	public static function addDiscoverCam($_config) {
		$eqLogic = new self();
		$eqLogic->setName($_config['ip']);
		$eqLogic->setConfiguration('username', $_config['username']);
		$eqLogic->setConfiguration('password', $_config['password']);
		$eqLogic->setConfiguration('ip', $_config['ip']);
		$eqLogic->setConfiguration('onvif_port', $_config['onvif_port']);
		$eqLogic->setConfiguration('protocole', $_config['protocole']);

		$deviceService = $_config['serviceUri'];
		$replace = array(
			$_config['username'] => '#username#',
			$_config['password'] => '#password#',
			$_config['ip'] => '#ip#',
			$_config['onvif_port'] => '#port#',
		);
		$deviceService = str_replace(array_keys($replace), $replace, $deviceService);

		$eqLogic->setConfiguration('serviceUri',  $deviceService);
		$eqLogic->setEqType_name(__CLASS__);
		$eqLogic->setIsVisible(1);
		$eqLogic->setIsEnable(1);
		$eqLogic->setConfiguration('device', 'onvif');
		$onvif = $eqLogic->getOnvifClient();

		if (is_object($onvif)) {
			try {
				$eqLogic->save();
			} catch (Exception $e) {
				$eqLogic->setName($_config['ip'] . rand(0, 9999));
				$eqLogic->save();
			}
			return $eqLogic->getId();
		}

		throw new Exception(
			__("Échec de connexion.", __FILE__) . '<br>' 
			. __("Assurez-vous d'avoir renseigné le bon nom d'utilisateur ainsi que le bon mot de passe.", __FILE__) . '<br>'
			. __("Si le problème persiste, tentez de redemarrer la caméra.", __FILE__)
		);
	}

	/*     * *********************Methode d'instance************************* */

	public function getOnvifClient($deviceService = false) {
		$onvif = new ponvif();
		$onvif->setUsername($this->getConfiguration('username'));
		$onvif->setPassword($this->getConfiguration('password'));
		$onvif->setIPAddress($this->getConfiguration('ip') . ':' . $this->getConfiguration('onvif_port', 80));
		$deviceService = $deviceService ? $deviceService : $this->getConfiguration('serviceUri');
		$replace = array(
			'#username#' => $this->getConfiguration('username'),
			'#password#' => $this->getConfiguration('password'),
			'#ip#' => $this->getConfiguration('ip'),
			'#port#' => $this->getConfiguration('onvif_port'),
		);
		$deviceService = str_replace(array_keys($replace), $replace, $deviceService);
		if ($deviceService != '') {
			$onvif->setMediaUri($deviceService);
		}
		try {
			$onvif->initialize();
		} catch(Exception $e) {
			return false;
		}
		return $onvif;
    }

	public function configOnvif() {
		$onvif = $this->getOnvifClient();
		if (is_object($onvif)) {
			$deviceService = null;
			$sources = $onvif->getSources();
			$profiles = $onvif->getProfiles();
			$token = $profiles[0]['@attributes']['token'] ?? '';
			$this->setConfiguration('cameraStreamProfileToken', $token); //save profiletoken for sending onvif ptz cmd
			try {
				$mediaUri = $onvif->media_GetStreamUri($sources[0][0]['profiletoken']);
			} catch (Exception $e) {
				$mediaUri = '';
			}
			$mediaUri = preg_replace('/(([0-9]{1,3}\.){3}[0-9]{1,3})/m', '#username#:#password#@#ip#', $mediaUri);
			$this->setConfiguration('cameraStreamAccessUrl', $mediaUri);
			$this->save(true);
		}
	}
  
	public function getConfigOnvif() {
		$return = array();
		$ip = $this->getConfiguration('ip');
		$username = $this->getConfiguration('username');
		$password = $this->getConfiguration('password');
		$onvif_port = $this->getConfiguration('onvif_port', 80);
		if ($ip == 'null' || $ip == '') {
			throw new Exception(__("L'adresse IP ne peut être vide.", __FILE__));
		}
		$search = false;
		foreach (camera::discoverCam() as $cam) {
			if ($cam['ip'] == $ip) {
				$deviceService = $cam['serviceUri'];
				$onvif_port =  $cam['onvif_port'];
				$onvif = $this->getOnvifClient($deviceService);
				if (!is_object($onvif)) {
					throw new Exception(
						__("Échec de connexion.", __FILE__) . '<br>' 
						. __("Assurez-vous d'avoir renseigné le bon nom d'utilisateur ainsi que le bon mot de passe.", __FILE__) . '<br>'
						. __("Si le problème persiste, tentez de redemarrer la caméra.", __FILE__)
					);
				}
				$search = true;
				$replace = array(
					$username => '#username#',
					$password => '#password#',
					$ip => '#ip#',
					$onvif_port => '#port#',
				);
				$deviceService = str_replace(array_keys($replace), $replace, $deviceService);
				$return['serviceUri'] = $deviceService;
				$return['onvif_port'] = $onvif_port;
				$profiles = $onvif->getProfiles();
				$token = $profiles[0]['@attributes']['token'] ?? '';
				$sources = $onvif->getSources();
				try {
					$cameraStreamAccessUrl = $onvif->media_GetStreamUri($sources[0][0]['profiletoken']);
				} catch (Exception $e) {
					$cameraStreamAccessUrl = '';
				}
				$cameraStreamAccessUrl = preg_replace('/(([0-9]{1,3}\.){3}[0-9]{1,3})/m', '#username#:#password#@#ip#', $cameraStreamAccessUrl);
				$return['cameraStreamProfileToken'] = $token;
				$return['cameraStreamAccessUrl'] = $cameraStreamAccessUrl;
				break;
			}
		}
		if (!$search) {
			throw new Exception(__("Échec de la découverte réseau.", __FILE__) . '<br>' . __("Assurez-vous que la caméra est sous tension ou redémarrez-la avant de relancer l'analyse.", __FILE__));
		}
		log::add(__CLASS__,'debug','[getConfigOnvif] [INFO] Return -> ' . json_encode($return));
        
		return array('configuration' => $return);
	}
  
	public function createCmdPresetOnvif() {
		$return = array();

		$token = $this->getConfiguration('cameraStreamProfileToken');
		if ($token == '') {
			throw new Exception(__("Le jeton de profil doit être renseigné", __FILE__));
		}

		$nbCreatepreset = 0;

		$onvif = new ponvif();
		$onvif->setUsername($this->getConfiguration('username'));
		$onvif->setPassword($this->getConfiguration('password'));
		$onvif->setIPAddress($this->getConfiguration('ip') . ':' . $this->getConfiguration('onvif_port', 80));

		try {	
			$onvif->initialize();
		} catch(Exception $e) {
			throw new Exception('[createCmdPresetOnvif]  KO  Etape initialize : ' . $e);
		}
		try {
			$presets = $onvif->ptz_GetPresets($token);
		} catch(Exception $e) {
			throw new Exception('[createCmdPresetOnvif]  KO  Etape ptz_GetPresets(' . $token . ') : ' . $e);
		}
		$nbpresetMax = 10;
		$nbpreset = 1;
		foreach ($presets as $preset) {
			if ($nbpreset > $nbpresetMax) break;
			// Fixes double encoding (Mojibake) caused by the XML server (UTF-8 header but ISO-8859-1 content).
			// The regex detects broken characters (e.g., "Ã©") and the conversion restores the original accent (e.g., "é").
			if (is_string($preset['Name']) && preg_match('/[\xC2-\xC3][\x80-\xBF]/', $preset['Name'])) {
				$preset['Name'] = mb_convert_encoding($preset['Name'], 'ISO-8859-1', 'UTF-8');
			}
			$logicalId = 'preset::' . preg_replace("/\s+/", '', $preset['Token']);
			if (!is_object($this->getCmd(null, $logicalId))) {
				log::add(__CLASS__,'debug','[createCmdPresetOnvif]  [NOTICE]  Création du preset avec logicalId ' . $logicalId);
				$cmdPreset = new cameraCmd();
				$cmdPreset->setName($preset['Name']);
				$cmdPreset->setType('action');
				$cmdPreset->setSubType('other');
				$cmdPreset->setEqLogic_id($this->getId());
				$cmdPreset->setConfiguration('token', $preset['Token']);
				$cmdPreset->setLogicalId($logicalId);
				try {
					$cmdPreset->save();
				} catch (Exception $e) {
					$cmdPreset->setName($preset['Name'] . rand(0, 9999));
					$cmdPreset->save();
				}
				$nbCreatepreset++;
			}
			$nbpreset++;
		}
		try {
			$node = $onvif->ptz_GetNode($token);
			$homeSupported = $node['HomeSupported'] ?? false;
		} catch(Exception $e) {
			throw new Exception('[createCmdPresetOnvif]  KO  Etape ptz_GetNode(' . $token . ') : ' . $e);
		}
		if ($homeSupported) {
			if (!is_object($this->getCmd(null, 'gotohome'))) {
				log::add(__CLASS__,'debug','[createCmdPresetOnvif]  [NOTICE]  Création de la commande gotohome');
				$cmdGotohome = new cameraCmd();
				$cmdGotohome->setName('Go to home');
				$cmdGotohome->setType('action');
				$cmdGotohome->setSubType('other');
				$cmdGotohome->setEqLogic_id($this->getId());
				$cmdGotohome->setLogicalId('gotohome');
				try {
					$cmdGotohome->save();
				} catch (Exception $e) {
					$cmdGotohome->setName('Go to home' . rand(0, 9999));
					$cmdGotohome->save();
				}
				$nbCreatepreset++;
			}
		}
		$return['createPreset'] = $nbCreatepreset;
		log::add(__CLASS__,'debug','[createCmdPresetOnvif] [INFO] Return -> ' . json_encode($return));
		return $return;
	}

	public function decrypt() {
		$this->setConfiguration('password', utils::decrypt($this->getConfiguration('password')));
		$this->setConfiguration('localApiKey', utils::decrypt($this->getConfiguration('localApiKey')));
	}

	public function encrypt() {
		$this->setConfiguration('password', utils::encrypt($this->getConfiguration('password')));
		$this->setConfiguration('localApiKey', utils::encrypt($this->getConfiguration('localApiKey')));
	}

	public function preSave() {
		if ($this->getConfiguration('alertMessageCommand') != '') {
			$cmd = cmd::byId(str_replace('#', '', $this->getConfiguration('alertMessageCommand')));
			if (is_object($cmd) && $cmd->getEqType_name() == __CLASS__) {
				throw new Exception(__('La "Commande d\'alerte" ne doit pas être de type caméra', __FILE__));
			}
		}
		if ($this->getConfiguration('localApiKey') == '') {
			$this->setConfiguration('localApiKey', config::genKey());
		}
		if ($this->getConfiguration('normal::refresh') == '') {
			$this->setConfiguration('normal::refresh', 1);
		}
		if ($this->getConfiguration('thumbnail::refresh') == '') {
			$this->setConfiguration('thumbnail::refresh', 5);
		}
		if ($this->getConfiguration('normal::compress') == '') {
			$this->setConfiguration('normal::compress', 70);
		}
		if ($this->getConfiguration('thumbnail::compress') == '') {
			$this->setConfiguration('thumbnail::compress', 30);
		}
		if ($this->getConfiguration('maxReccordTime') == '') {
			$this->setConfiguration('maxReccordTime', 600);
		}
		if ($this->getConfiguration('cameraStreamAccessUrl') == '' && $this->getConfiguration('streamRTSP') == 1) {
			$this->setConfiguration('streamRTSP', 0);
		}
		$this->setConfiguration('hasPullFunction', 0);
		foreach (ls(dirname(__FILE__) . '/../config/devices', '*', false, array('folders', 'quiet')) as $folder) {
			foreach (ls(dirname(__FILE__) . '/../config/devices/' . $folder, $this->getConfiguration('device') . '.php', false, array('files', 'quiet')) as $file) {
				$this->setConfiguration('hasPullFunction', $folder . $file);
				break;
			}
		}
		if ($this->getIsEnable() == 0) {
			try {
				if (is_object($this->getCmd(null, 'recordState')) && $this->getCmd(null, 'recordState')->execCmd() == 1) {
					$this->stopRecord();
				}
			} catch (Exception $e) {
			}
		}
	}

	public function preInsert() {
		// we need to keep this even if already done in postSave to make sure that duplicated eqLogic have a new key
		$this->setConfiguration('localApiKey', config::genKey());
	}

	public function preUpdate() {
		$this->setCategory('security', 1);
		if ($this->getConfiguration('ip') == '') {
			throw new Exception(__("L'adresse IP de la caméra doit être renseignée", __FILE__));
		}
	}
	public function postSave() {
		if ($this->getConfiguration('applyDevice') != $this->getConfiguration('device')) {
			$this->applyModuleConfiguration();
		}
		$urlFlux = $this->getCmd(null, 'urlFlux');
		if (!is_object($urlFlux)) {
			$urlFlux = new cameraCmd();
		}
		$urlFlux->setName(__('Flux vidéo', __FILE__));
		$urlFlux->setConfiguration('request', '-');
		$urlFlux->setType('info');
		$urlFlux->setLogicalId('urlFlux');
		$urlFlux->setIsVisible(0);
		$urlFlux->setEqLogic_id($this->getId());
		$urlFlux->setSubType('string');
		$urlFlux->setDisplay('generic_type', 'CAMERA_URL');
		$urlFlux->save();

		$browseRecord = $this->getCmd(null, 'browseRecord');
		if (is_object($browseRecord)) {
			$browseRecord->remove();
		}

		$recordState = $this->getCmd(null, 'recordState');
		if (!is_object($recordState)) {
			$recordState = new cameraCmd();
		}
		$recordState->setName(__('Statut enregistrement', __FILE__));
		$recordState->setConfiguration('recordState', 1);
		$recordState->setConfiguration('request', '-');
		$recordState->setType('info');
		$recordState->setLogicalId('recordState');
		$recordState->setIsVisible(0);
		$recordState->setEqLogic_id($this->getId());
		$recordState->setSubType('binary');
		$recordState->setDisplay('generic_type', 'CAMERA_RECORD_STATE');
		$recordState->save();

		$stopRecordCmd = $this->getCmd(null, 'stopRecordCmd');
		if (!is_object($stopRecordCmd)) {
			$stopRecordCmd = new cameraCmd();
		}
		$stopRecordCmd->setName(__('Arrêter enregistrement', __FILE__));
		$stopRecordCmd->setConfiguration('request', '-');
		$stopRecordCmd->setType('action');
		$stopRecordCmd->setLogicalId('stopRecordCmd');
		$stopRecordCmd->setEqLogic_id($this->getId());
		$stopRecordCmd->setSubType('other');
		$stopRecordCmd->setOrder(999);
		$stopRecordCmd->setDisplay('icon', '<i class="fa fa-stop"></i>');
		$stopRecordCmd->setDisplay('generic_type', 'CAMERA_STOP');
		$stopRecordCmd->save();

		$takeSnapshot = $this->getCmd(null, 'takeSnapshot');
		if (!is_object($takeSnapshot)) {
			$takeSnapshot = new cameraCmd();
		}
		$takeSnapshot->setName(__('Capture', __FILE__));
		$takeSnapshot->setConfiguration('request', '-');
		$takeSnapshot->setType('action');
		$takeSnapshot->setLogicalId('takeSnapshot');
		$takeSnapshot->setEqLogic_id($this->getId());
		$takeSnapshot->setSubType('other');
		$takeSnapshot->setOrder(999);
		$takeSnapshot->setDisplay('icon', '<i class="far fa-image"></i>');
		$takeSnapshot->setDisplay('generic_type', 'CAMERA_TAKE');
		$takeSnapshot->save();

		$sendSnapshot = $this->getCmd(null, 'sendSnapshot');
		if (!is_object($sendSnapshot)) {
			$sendSnapshot = new cameraCmd();
		}
		$sendSnapshot->setName(__('Enregistrer', __FILE__));
		$sendSnapshot->setConfiguration('request', '-');
		$sendSnapshot->setType('action');
		$sendSnapshot->setLogicalId('sendSnapshot');
		$sendSnapshot->setEqLogic_id($this->getId());
		$sendSnapshot->setSubType('message');
		$sendSnapshot->setIsVisible(0);
		$sendSnapshot->setDisplay('title_placeholder', __('Nombre captures ou options', __FILE__));
		$sendSnapshot->setDisplay('message_placeholder', __("Commande message d'envoi des captures", __FILE__));
		$sendSnapshot->setDisplay('message_cmd_type', 'action');
		$sendSnapshot->setDisplay('message_cmd_subtype', 'message');
		$sendSnapshot->setDisplay('generic_type', 'CAMERA_RECORD');
		$sendSnapshot->save();
		$urlFlux->event($this->getUrl($this->getConfiguration('urlStream'), true));

		if ($this->getConfiguration('commandOn') != '' && $this->getConfiguration('commandOff') != '') {
			$on = $this->getCmd(null, 'on');
			if (!is_object($on)) {
				$on = new cameraCmd();
			}
			$on->setName(__('Allumer', __FILE__));
			$on->setOrder(-1);
			$on->setType('action');
			$on->setLogicalId('on');
			$on->setEqLogic_id($this->getId());
			$on->setDisplay('generic_type', 'CAMERA_PRESET');
			$on->setSubType('other');
			$on->setDisplay('icon', '<i class="fas fa-check"></i>');
			$on->setConfiguration('request', '-');
			$on->save();

			$off = $this->getCmd(null, 'off');
			if (!is_object($off)) {
				$off = new cameraCmd();
			}
			$off->setName(__('Eteindre', __FILE__));
			$off->setOrder(-1);
			$off->setType('action');
			$off->setLogicalId('off');
			$off->setEqLogic_id($this->getId());
			$off->setSubType('other');
			$off->setDisplay('generic_type', 'CAMERA_PRESET');
			$off->setDisplay('icon', '<i class="fas fa-times"></i>');
			$off->setConfiguration('request', '-');
			$off->save();
		} else {
			$on = $this->getCmd(null, 'on');
			if (is_object($on)) {
				$on->remove();
			}
			$off = $this->getCmd(null, 'off');
			if (is_object($off)) {
				$off->remove();
			}
		}
		if ($this->getConfiguration('streamRTSP') == 1) {
			$processes = array_merge(system::ps('ffmpeg.*' . $this->getConfiguration('localApiKey')), system::ps('rtsp-to-hls.sh.*' . $this->getConfiguration('localApiKey')));
			foreach ($processes as $process) {
				system::kill($process['pid']);
			}
			sleep(2);
			shell_exec(system::getCmdSudo() . ' rm -f ' . __DIR__ . '/../../data/' . $this->getConfiguration('localApiKey') . '.m3u8');
			shell_exec(system::getCmdSudo() . ' rm -f ' . __DIR__ . '/../../data/segments/' . $this->getConfiguration('localApiKey') . '-*.ts');
		}
		self::deamon_start();
	}

	public function toHtml($_version = 'dashboard', $_fluxOnly = false) {
		if ($_fluxOnly) {
			$replace = $this->preToHtml($_version, array(), true);
		} else {
			$replace = $this->preToHtml($_version);
		}
		if (!is_array($replace)) {
			return $replace;
		}
		$version = jeedom::versionAlias($_version);
		$action = '';
		$info = '';
		foreach ($this->getCmd() as $cmd) {
			if ($cmd->getIsVisible() == 1) {
				if ($cmd->getLogicalId() != 'urlFlux' && $cmd->getLogicalId() != 'stopRecordCmd' && $cmd->getLogicalId() != 'recordCmd' && $cmd->getLogicalId() != 'recordState' && $cmd->getConfiguration('stopCmd') != 1) {
					if ($cmd->getType() == 'action' && $cmd->getSubType() == 'other') {
						$replaceCmd = array(
							'#id#' => $cmd->getId(),
							'#stopCmd#' => ($cmd->getConfiguration('stopCmdUrl') != '') ? 1 : 0,
							'#name#' => ($cmd->getDisplay('icon') != '') ? $cmd->getDisplay('icon') : $cmd->getName(),
						);
						$action .= template_replace($replaceCmd, getTemplate('core', $version, 'camera_action', __CLASS__)) . ' ';
						if ($cmd->getDisplay('forceReturnLineAfter', 0) == 1) {
							$action .= '<div class="break"></div>';
						}
					} else {
						if ($cmd->getType() == 'info') {
							$info .= $cmd->toHtml($_version);
							if ($cmd->getDisplay('forceReturnLineAfter', 0) == 1) {
								$info .= '<div class="break"></div>';
							}
						} else {
							$action .= $cmd->toHtml($_version);
							if ($cmd->getDisplay('forceReturnLineAfter', 0) == 1) {
								$action .= '<div class="break"></div>';
							}
						}
					}
				}
			}
		}
		$stopRecord = $this->getCmd(null, 'stopRecordCmd');
		$sendSnapshot = $this->getCmd(null, 'sendSnapshot');
		$recordState = $this->getCmd(null, 'recordState');
		$replace_action = array(
			'#record_id#' => is_object($sendSnapshot) ? $sendSnapshot->getId() : '""',
			'#stopRecord_id#' => is_object($stopRecord) ? $stopRecord->getId() : '""',
			'#recordState#' => is_object($recordState) ? $recordState->execCmd() : '0',
			'#recordState_id#' => is_object($recordState) ? $recordState->getId() : '""',
		);
		$on = $this->getCmd(null, 'on');
		$off = $this->getCmd(null, 'off');
		if (is_object($on) && $on->getIsVisible() == 1) {
			$replace['#cmd_on_id#'] = $on->getId();
		} else {
			$replace['#cmd_on_id#'] = '""';
		}
		if (is_object($off) && $off->getIsVisible() == 1) {
			$replace['#cmd_off_id#'] = $off->getId();
		} else {
			$replace['#cmd_off_id#'] = '""';
		}
		$action .= template_replace($replace_action, getTemplate('core', jeedom::versionAlias($_version), 'camera_record', __CLASS__));

		$replace['#action#'] = $action;
		$replace['#info#'] = $info;
		if ($this->getConfiguration('streamRTSP') == 1) {
			$replace['#url#'] = 'plugins/camera/data/' . $this->getConfiguration('localApiKey') . '.m3u8';
		} else {
			$replace['#url#'] = $this->getUrl($this->getConfiguration('urlStream'), true);
		}
		$replace['#refreshDelaySlow#'] = $this->getConfiguration('thumbnail::refresh', 1) * 1000;
		$replace['#refreshDelayFast#'] = $this->getConfiguration('normal::refresh', 5) * 1000;
		if ($version == 'mobile') {
			$replace['#refreshDelaySlow#'] = $this->getConfiguration('thumbnail::mobilerefresh', 1) * 1000;
			$replace['#refreshDelayFast#'] = $this->getConfiguration('normal::mobilerefresh', 5) * 1000;
		}
		if ($this->getConfiguration('streamRTSP') == 1) {
			if ($_fluxOnly) {
				return $this->postToHtml($_version, template_replace($replace, getTemplate('core', jeedom::versionAlias($version), 'camera_stream_only', __CLASS__)));
			}
			return $this->postToHtml($_version, template_replace($replace, getTemplate('core', jeedom::versionAlias($version), 'camera_stream', __CLASS__)));
		} else if (!$_fluxOnly) {
			return $this->postToHtml($_version, template_replace($replace, getTemplate('core', jeedom::versionAlias($version), 'camera', __CLASS__)));
		} else {
			return template_replace($replace, getTemplate('core', jeedom::versionAlias($version), 'camera_flux_only', __CLASS__));
		}
	}

	public function getUrl($_complement = '', $_flux = false) {
		$replace = array(
			'#username#' => urlencode($this->getConfiguration('username')),
			'#password#' => urlencode($this->getConfiguration('password')),
		);
		if ($_flux) {
			return 'plugins/camera/core/php/snapshot.php?id=' . $this->getId() . '&apikey=' . $this->getConfiguration('localApiKey');
		}
		$url = $this->getConfiguration('protocole', 'http');
		$url .= '://';
		if ($this->getConfiguration('username') != '') {
			$url .= urlencode($this->getConfiguration('username')) . ':' . urlencode($this->getConfiguration('password')) . '@';
		}
		$port = $this->getConfiguration('port');
		$url .= $this->getConfiguration('ip');
		if ($port != '') {
			$url .= ':' . $port;
		}
		$url = str_replace(array_keys($replace), $replace, $url);
		$complement = str_replace(array_keys($replace), $replace, $_complement);
		if (strpos($complement, '/') !== 0) {
			$complement = '/' . $complement;
		}
		return $url . $complement;
	}

	private function applyModuleConfiguration() {
		$this->setConfiguration('applyDevice', $this->getConfiguration('device'));
		$this->save(true);
		if ($this->getConfiguration('device') == '') {
			return;
		}
		if ($this->getConfiguration('device') == 'onvif') {
			$this->configOnvif();
		}
		$device = self::devicesParameters($this->getConfiguration('device'));
		if (!is_array($device) || !isset($device['commands'])) {
			return;
		}
		$this->import($device);
	}

	public function recordCam($_args = 300, $_sendTo = null) {
		if (count(system::ps('core/php/record.php id=' . $this->getId())) > 0) {
			return true;
		}
		$cmd = 'php ' . dirname(__FILE__) . '/../../core/php/record.php id=' . $this->getId();
		if (!is_numeric($_args)) {
			$cmd .= ' ' . $_args;
		} else {
			$cmd .= ' nbSnap=' . escapeshellarg($_args);
		}
		if ($_sendTo != null) {
			$cmd .= ' sendTo=' . escapeshellarg($_sendTo);
		}
		$cmd .= ' >> ' . log::getPathToLog('camera_record') . ' 2>&1 &';
		shell_exec($cmd);
	}

	public function stopRecord() {
		if (count(system::ps('core/php/record.php id=' . $this->getId())) > 0) {
			system::kill('core/php/record.php id=' . $this->getId(), false);
			sleep(1);
			if (count(system::ps('core/php/record.php id=' . $this->getId())) > 0) {
				sleep(1);
				system::kill('core/php/record.php id=' . $this->getId(), true);
			}
		}
		if (count(system::ps('core/php/record.php id=' . $this->getId())) == 0 && $this->getCmd(null, 'recordState')->execCmd() == 1) {
			$this->getCmd(null, 'recordState')->event(0);
			$this->refreshWidget();
		}
		return true;
	}

	public function sendSnap($_files, $_background = false, $_part = '') {
		if (init('sendTo') == '' || count($_files) == 0) {
			return;
		}
		if ($_background) {
			$this->setCache('fileToSend', $_files);
			$cmd = 'php ' . dirname(__FILE__) . '/../../core/php/sendSnapshot.php id=' . $this->getId();
			$cmd .= ' sendTo="' . init('sendTo') . '"';
			$cmd .= ' title="' . init('title') . '"';
			$cmd .= ' message="' . init('message') . '"';
			$cmd .= ' part="' . $_part . '"';
			$cmd .= ' >> ' . log::getPathToLog('camera_record') . ' 2>&1 &';
			log::add(__CLASS__, 'debug', $cmd);
			shell_exec($cmd);
			return;
		}
		$options = array();
		$options['files'] = $_files;
		if (null !== init('title') && init('title') != '') {
			$options['title'] = init('title');
		} else {
			$options['title'] = __('Alerte sur la caméra', __FILE__) . $this->getName() . ' ' . __('à', __FILE__) . ' ' . date('Y-m-d H:i:s') . $_part;
		}
		if (null !== init('message') && init('message') != '') {
			$options['message'] = init('message') . $_part;
		} else {
			$options['message'] = __('Alerte sur la caméra', __FILE__) . $this->getName() . ' ' . __('à', __FILE__) . ' ' . date('Y-m-d H:i:s') . $_part;
		}
		$cmds = explode('&&', init('sendTo'));
		foreach ($cmds as $id) {
			$cmd = cmd::byId(str_replace('#', '', $id));
			if (!is_object($cmd)) {
				continue;
			}
			try {
				$cmd->execCmd($options);
			} catch (Exception $e) {
				log::add(__CLASS__, 'error', '[camera/sendSnap] ' . __("Erreur lors de l'envoi des images", __FILE__) . ' : ' . $cmd->getHumanName() . ' => ' . log::exception($e));
			}
		}
	}

	public function convertMovie() {
		$output_dir = calculPath(config::byKey('recordDir', __CLASS__));
		$output_dir .= '/' . $this->getId();
		$output_file = '';
		$start = '';
		if (file_exists($output_dir . '/movie_temp')) {
			$output_file = $output_dir . '/' . str_replace(' ', '-', $this->getName()) . '_' . date('Y-m-d_H-i-s') . '.mp4';
			$files = scandir($output_dir . '/movie_temp');
			if (count($files) > 1) {
				$first_number = substr($files[2], 0, 6);
				$start = '-start_number ' . $first_number . ' ';
			}
			$framerate = $this->getConfiguration('videoFramerate', 1);
			$engine = config::byKey('rtsp::engine', __CLASS__, 'avconv');
			shell_exec($engine . ' -framerate ' . $framerate . ' ' . $start . ' -f image2 -i ' . $output_dir . '/movie_temp/%06d.' . str_replace(' ', '-', $this->getName()) . '.jpg -pix_fmt yuv420p ' . $output_file);
			shell_exec(system::getCmdSudo() . 'rm -rf ' . $output_dir . '/movie_temp');
			return $output_file;
		}
		return $output_file;
	}

	public function stopCam() {
		if (count(system::ps('core/php/stopCam.php id=' . $this->getId())) > 0) {
			return true;
		}
		$this->stopRecord();
		$cmd = ' php ' . dirname(__FILE__) . '/../../core/php/stopCam.php id=' . $this->getId();
		$cmd .= ' >> ' . log::getPathToLog('camera_record') . ' 2>&1 &';
		shell_exec($cmd);
	}

	public function getSnapshot($_takesnapshot = false) {
		$inprogress = cache::bykey(__CLASS__ . $this->getId() . 'inprogress');
		$info = $inprogress->getValue(array('state' => 0, 'datetime' => strtotime('now')));
		if ($info['state'] == 1 && (strtotime('now') - 2) <= $info['datetime']) {
			$cahe = cache::bykey(__CLASS__ . $this->getId() . 'cache');
			if ($cahe->getValue() != '') {
				return $cahe->getValue();
			}
		}
		cache::set(__CLASS__ . $this->getId() . 'inprogress', array('state' => 1, 'datetime' => strtotime('now')));
		$replace = array(
			'#username#' => urlencode($this->getConfiguration('username')),
			'#password#' => urlencode($this->getConfiguration('password')),
			'#ip#' => urlencode($this->getConfiguration('ip')),
			'#port#' => urlencode($this->getConfiguration('port')),
		);
		if ($this->getConfiguration('urlStream') == '' && $this->getConfiguration('cameraStreamAccessUrl') != '') {
			$engine = config::byKey('rtsp::engine', __CLASS__, 'avconv');
			shell_exec($engine . ' ' . $this->getConfiguration('rtsp_option', '') . ' -i "' . trim(str_replace(array_keys($replace), $replace, $this->getConfiguration('cameraStreamAccessUrl'))) . '" -frames:v 1 -y -r 1 -vsync 1 -qscale 1 -f image2 ' . jeedom::getTmpFolder(__CLASS__) . '/' . $this->getId() . '.jpeg 2>&1 >> /dev/null');
			$data = file_get_contents(jeedom::getTmpFolder(__CLASS__) . '/' . $this->getId() . '.jpeg');
			unlink(jeedom::getTmpFolder(__CLASS__) . '/' . $this->getId() . '.jpeg');
		} else if (strpos($this->getConfiguration('urlStream'), '::') !== false) {
			$class = explode('::', $this->getConfiguration('urlStream'))[0];
			$function = explode('::', $this->getConfiguration('urlStream'))[1];
			if (!method_exists($class, $function)) {
				$data = '';
				log::add(__CLASS__, 'debug', __('Impossible de trouver la fonction', __FILE__) . ' ' . $class . '::' . $function);
			} else {
				$data = $class::$function($this);
			}
		} else {
			$ch = curl_init();
			curl_setopt($ch, CURLOPT_URL, $this->getUrl(str_replace(array_keys($replace), $replace, $this->getConfiguration('urlStream'))));
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
			curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
			curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_ANY);
			if ($this->getConfiguration('username') != '') {
				$userpwd = urlencode($this->getConfiguration('username')) . ':' . urlencode($this->getConfiguration('password'));
				curl_setopt($ch, CURLOPT_USERPWD, $userpwd);
				$headers = array(
					'Content-Type:application/json',
					'Authorization: Basic ' . base64_encode($this->getConfiguration('username') . ':' . $this->getConfiguration('password')),
				);
				curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
			}
			$data = curl_exec($ch);
			if (curl_error($ch)) {
				log::add(__CLASS__, 'debug', __('Erreur sur ', __FILE__) . $this->getHumanName() . ' : ' . curl_error($ch));
			}
			curl_close($ch);
		}
		cache::set(__CLASS__ . $this->getId() . 'cache', $data);
		cache::set(__CLASS__ . $this->getId() . 'inprogress', array('state' => 0, 'datetime' => ''));
		return $data;
	}

	public function takeSnapshot($_forVideo = 0, $_number = 0) {
		$output_dir = calculPath(config::byKey('recordDir', __CLASS__));
		if (!file_exists($output_dir)) {
			if (!mkdir($output_dir, 0777, true)) {
				throw new Exception(__('Impossible de créer le dossier', __FILE__) . ' ' . $output_dir);
			}
		}
		if (!is_writable($output_dir)) {
			throw new Exception(__("Impossible d'écrire dans le dossier", __FILE__) . ' ' . $output_dir);
		}
		$output_dir .= '/' . $this->getId();
		if (!file_exists($output_dir)) {
			if (!mkdir($output_dir, 0777, true)) {
				throw new Exception(__('Impossible de créer le dossier', __FILE__) . ' ' . $output_dir);
			}
		}
		if (!is_writable($output_dir)) {
			throw new Exception(__("Impossible d'écrire dans le dossier", __FILE__) . ' ' . $output_dir);
		}
		$snapshot = $this->getSnapshot(true);
		if (empty($snapshot)) {
			throw new Exception(__('Le fichier est vide', __FILE__) . ' : ' . $output_dir);
		}
		if ($_forVideo == 1) {
			$output_dir .= '/movie_temp';
			if (!file_exists($output_dir)) {
				if (!mkdir($output_dir, 0777, true)) {
					throw new Exception(__('Impossible de créer le dossier', __FILE__) . ' ' . $output_dir);
				}
			}
			if ($_number == 2) {
				shell_exec(system::getCmdSudo() . 'rm ' . $output_dir . '/* > /dev/null 2>&1');
			}
			$number = str_pad($_number, 6, '0', STR_PAD_LEFT);
			$output_file = $output_dir . '/' . $number . '.' . str_replace(' ', '-', $this->getName()) . '.jpg';
		} else {
			$output_file = $output_dir . '/' . str_replace(' ', '-', $this->getName()) . '_' . date('Y-m-d_H-i-s') . '.jpg';
		}
		file_put_contents($output_file, $snapshot);
		return $output_file;
	}

	public function removeAllSnapshot() {
		$output_dir = calculPath(config::byKey('recordDir', __CLASS__));
		if (!file_exists($output_dir)) {
			if (!mkdir($output_dir, 0777, true)) {
				throw new Exception(__('Impossible de créer le dossier', __FILE__) . ' ' . $output_dir);
			}
		}
		if (!is_writable($output_dir)) {
			throw new Exception(__("Impossible d'écrire dans le dossier", __FILE__) . ' ' . $output_dir);
		}
		$output_dir .= '/' . $this->getId();
		if (!file_exists($output_dir)) {
			if (!mkdir($output_dir, 0777, true)) {
				throw new Exception(__('Impossible de créer le dossier', __FILE__) . ' ' . $output_dir);
			}
		}
		if (!is_writable($output_dir)) {
			throw new Exception(__("Impossible d'écrire dans le dossier", __FILE__) . ' ' . $output_dir);
		}
		shell_exec(system::getCmdSudo() . 'rm -rf ' . $output_dir);
	}

	public function export($_withCmd = true) {
		if ($this->getConfiguration('device') != '') {
			return array(
				$this->getConfiguration('device') => self::devicesParameters($this->getConfiguration('device')),
			);
		} else {
			$export = parent::export();
			if (isset($export['configuration']['device'])) {
				unset($export['configuration']['device']);
			}
			if (isset($export['configuration']['ip'])) {
				unset($export['configuration']['ip']);
			}
			if (isset($export['configuration']['port'])) {
				unset($export['configuration']['port']);
			}
			if (isset($export['configuration']['username'])) {
				unset($export['configuration']['username']);
			}
			if (isset($export['configuration']['password'])) {
				unset($export['configuration']['password']);
			}
			if (isset($export['configuration']['applyDevice'])) {
				unset($export['configuration']['applyDevice']);
			}
			if (isset($export['configuration']) && count($export['configuration']) == 0) {
				unset($export['configuration']);
			}
			if (isset($export['_object'])) {
				unset($export['_object']);
			}
			if (isset($export['cmd'])) {
				$export['commands'] = $export['cmd'];
				unset($export['cmd']);
			}
			return array(
				'todo.todo' => $export,
			);
		}
	}

	public function getImage() {
		if (method_exists($this, 'getCustomImage')) {
			$customImage = $this->getCustomImage();
			if ($customImage !== null) {
				return $customImage;
			}
		}
		if (file_exists(__DIR__ . '/../config/devices/' . self::getImgFilePath($this->getConfiguration('device')) . '.png')) {
			return 'plugins/camera/core/config/devices/' . self::getImgFilePath($this->getConfiguration('device')) . '.png';
		}
		return 'plugins/camera/core/config/devices/' . self::getImgFilePath($this->getConfiguration('device')) . '.jpg';
	}

	public static function backupExclude() {
		// retourne le répertoire des datas à ne pas enregistrer dans le backup Jeedom
		return ['data'];
	}
	/*     * **********************Getteur Setteur*************************** */
}

class cameraCmd extends cmd {
	/*     * *************************Attributs****************************** */

	/*     * ***********************Methode static*************************** */

	/*     * *********************Methode d'instance************************* */

	public function dontRemoveCmd() {
		if (in_array($this->getLogicalId(), array('on', 'off', 'urlFlux', 'recordState', 'stopRecordCmd', 'takeSnapshot', 'sendSnapshot'))) {
			return true;
		}
		return false;
	}

	public function execute($_options = null) {
		if (isset($_options['stopCmd']) && $_options['stopCmd'] == 1) {
			$request = $this->getConfiguration('stopCmdUrl');
		} else {
			$request = $this->getConfiguration('request');
		}
		switch ($this->getType()) {
			case 'action':
				switch ($this->getSubType()) {
					case 'slider':
						if (!isset($_options['slider'])) {
							$_options['slider'] = 0;
						}
						$request = str_replace('#slider#', $_options['slider'], $request);
						break;
					case 'color':
						$request = str_replace('#color#', $_options['color'], $request);
						break;
					case 'select':
						$request = str_replace('#select#', $_options['select'], $request);
						break;
				}
				break;
		}
		/** @var camera */
		$eqLogic = $this->getEqLogic();
		$logicalId = $this->getLogicalId();
		if ($logicalId === 'recordCmd') {
			$eqLogic->recordCam($_options['slider']);
			return true;
		}
		if ($logicalId === 'stopRecordCmd') {
			$eqLogic->stopRecord();
			return true;
		}
		if ($logicalId === 'takeSnapshot') {
			$eqLogic->takeSnapshot();
			return true;
		}
		if ($logicalId === 'on') {
			$cmd = cmd::byId(str_replace('#', '', $eqLogic->getConfiguration('commandOn')));
			if (!is_object($cmd)) {
				throw new Exception(__('Impossible de trouver la commande "Allumer"', __FILE__));
			}
			$cmd->execCmd();
			return true;
		}
		if ($logicalId === 'off') {
			if ($eqLogic->getCmd(null, 'recordState')->execCmd() == 1) {
				$eqLogic->stopCam();
				return true;
			}
			$eqLogic->stopRecord();
			$cmd = cmd::byId(str_replace('#', '', $eqLogic->getConfiguration('commandOff')));
			if (!is_object($cmd)) {
				throw new Exception(__('Impossible de trouver la commande "Eteindre"', __FILE__));
			}
			$cmd->execCmd();
			return true;
		}
		if ($logicalId === 'sendSnapshot') {
			if (!isset($_options['title'])) {
				$_options['title'] = '';
			}
			if (!isset($_options['message'])) {
				$_options['message'] = '';
			}
			$eqLogic->recordCam($_options['title'], $_options['message']);
			return true;
		}
		if ($eqLogic->getConfiguration('device') == 'onvif' && $request == '') {
			$profileToken = $eqLogic->getConfiguration('cameraStreamProfileToken');
			$speedX = $eqLogic->getConfiguration('speed_x', 1);
			$speedY = $eqLogic->getConfiguration('speed_y', 1);
			$speedZ = $eqLogic->getConfiguration('speed_z', 1);
			$sleep = $eqLogic->getConfiguration('delay_stop', 0) * 1000;
			$onvif = $eqLogic->getOnvifClient();
			if (!is_object($onvif)) {
				throw new Exception(
					__("Échec de connexion.", __FILE__) . '<br>' 
					. __("Assurez-vous d'avoir renseigné le bon nom d'utilisateur ainsi que le bon mot de passe.", __FILE__) . '<br>'
					. __("Si le problème persiste, tentez de redemarrer la caméra.", __FILE__)
				);
			}

			$action = false;

			try {
				switch ($logicalId) {
					case 'ptzleft':
						$onvif->ptz_ContinuousMove($profileToken, -$speedX, 0);
						$action = true;
						break;
					case 'ptzright':
						$onvif->ptz_ContinuousMove($profileToken, $speedX, 0);
						$action = true;
						break;
					case 'ptzup':
						$onvif->ptz_ContinuousMove($profileToken, 0, $speedY);
						$action = true;
						break;
					case 'ptzdown':
						$onvif->ptz_ContinuousMove($profileToken, 0, -$speedY);
						$action = true;
						break;
					case 'ptzzoomin':
					case 'ptzzoomout':
						$onvif->ptz_ContinuousMoveZoom($profileToken, ($logicalId === 'ptzzoomout') ? -$speedZ : $speedZ);
						$action = true;
						break;
					case 'ptzmovestop':
						$onvif->ptz_ContinuousMove($profileToken, 0, 0);
						break;
					case 'ptzstop':
						$onvif->ptz_Stop($profileToken, 'true', 'true');
						break;
					case 'ptzreboot':
						$onvif->core_SystemReboot();
						break;
					case 'gotohome':
						$onvif->ptz_GotoHomePosition($profileToken, $speedX, $speedY, $speedZ);
						break;
				}

				if ($action && strpos($request = $this->getConfiguration('stopCmdUrl'), '#') === 0) {
					usleep($sleep);
					$cmd = cmd::byId(str_replace('#', '', $request));
					if (is_object($cmd)) {
						$cmd->execCmd();
					}
					return true;
				} else if ($action) {
					usleep($sleep);
					$onvif->ptz_Stop($profileToken, 'true', 'true');
					return true;
                }

				//////////// Preset /////////////////
				if (strpos($logicalId, 'preset') !== false) {
					$presetToken = $this->getConfiguration('token', '');
					if ($presetToken != '') {
						$onvif->ptz_GotoPreset($profileToken, $presetToken, $speedX, $speedY, $speedZ);
					}
				}
				//////////////////////////////////
			} catch (Exception $e) {
				log::add('camera', 'debug', 'onvif error reason for ' . $logicalId . ' : ' . json_encode($onvif->getLastResponse()));
			}
		}

		if (strpos($request, '#') === 0) {
			$cmd = cmd::byId(str_replace('#', '', $request));
			if (is_object($cmd)) {
				$cmd->execCmd();
			}
		} else {
			$url = $eqLogic->getUrl($request);
			if (strpos($request, 'curl ') !== false) {
				$replace = array(
					'#username#' => $eqLogic->getConfiguration('username'),
					'#password#' => $eqLogic->getConfiguration('password'),
					'#ip#' => $eqLogic->getConfiguration('ip'),
					'#port#' => $eqLogic->getConfiguration('port'),
				);
				$request = str_replace(array_keys($replace), $replace, $request);
				log::add('camera', 'debug', 'Executing ' . $request);
				shell_exec($request);
			} else {
				$http = new com_http($url, $eqLogic->getConfiguration('username'), $eqLogic->getConfiguration('password'));
				$http->setNoReportError(true);
				$http->setCURLOPT_HTTPAUTH(CURLAUTH_ANY);
				$headers = array(
					'User-Agent: Jeedom',
				);
				$http->setHeader($headers);
				$http->exec(2);
			}
		}
		return true;
	}

	/*     * **********************Getteur Setteur*************************** */
}