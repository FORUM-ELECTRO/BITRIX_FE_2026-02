<?php

/**
 * Перегрузка классов
 */

$classDirectoryPath = __DIR__ . '/classes';

/**
 * Конфигуратор переопределяемых классов
 */
$config = [
    'Bitrix\\Disk\\Uf\\ForumMessageConnector' => [
		'classPath' => $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/disk/lib/uf/forummessageconnector.php',
        'overrideClass' => 'disk\\override\\ForumMessageConnector',
        'replace' => [
            'final class ForumMessageConnector' => 'class ForumMessageConnector',
			 '/final\s+class\s+ForumMessageConnector/' => 'class ForumMessageConnector',
			'private static function getDataToCheck' => 'protected static function getDataToCheck',
        ]
    ]
];

/**
 * Регистрация автозагрузчика
 */

spl_autoload_register(function ($baseClassName) use ($config, $classDirectoryPath) {

    if (!empty($config[$baseClassName])) {

        $classParts = explode('\\', $baseClassName);
        $className = array_pop($classParts);
        $namespace = implode('\\', array_filter($classParts));

        $virtualClassName = "___Virtual{$className}";

        if (file_exists($config[$baseClassName]['classPath'])) {
			$classContent = file_get_contents($config[$baseClassName]['classPath']);
			$classContent = preg_replace('#^<\?(?:php)?\s*#', '', $classContent);
			$classContent = str_replace("class {$className}", "class {$virtualClassName}", $classContent);

			$classContent = preg_replace('/final\s+class\s+'.$virtualClassName.'/', 'class '.$virtualClassName, $classContent);
		
			if(!empty($config[$baseClassName]['replace'])) {
				foreach ($config[$baseClassName]['replace'] as $from => $to) {
					if (strpos($from, '/') === 0) {
						$classContent = preg_replace($from, $to, $classContent);
					} else {
						$classContent = str_replace($from, $to, $classContent);
					}
				}
			}
		  
			eval($classContent);
		}

        $classFilePath = $classDirectoryPath . '/' . str_replace('\\', '/', $config[$baseClassName]['overrideClass']) . '.php';

        if (file_exists($classFilePath)) {
            $overrideClassContent = file_get_contents($classFilePath);
            $overrideClassContent = preg_replace('#^<\?(?:php)?\s*#', '', $overrideClassContent);
            $overrideClassContent = preg_replace('#extends ([^\s]+)#', "extends {$virtualClassName}", $overrideClassContent);

            $overrideClassContent = preg_replace('#namespace ([^\s]+);#',
                $namespace ? "namespace {$namespace};" : "",
                $overrideClassContent);

            eval($overrideClassContent);
            return;
        }

    }
}, true, true);