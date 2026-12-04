<?
namespace disk\override;

use Bitrix\Forum\MessageTable;
use Bitrix\Forum\TopicTable;
use Bitrix\Main\Loader;

/** Файлы комментариев БП читают все авторизованные; остальное — штатная логика ядра. */
class ForumMessageConnector extends  ___VirtualForumMessageConnector
{
	/** @var array<int, bool> */
	private array $canReadOverrideCache = [];

	private ?bool $isWorkflowTopic = null;

	public function canRead($userId)
	{
		$userId = (int)$userId;

		if (isset($this->canReadOverrideCache[$userId]))
		{
			return $this->canReadOverrideCache[$userId];
		}

		// кеш обязателен: canDownload() спрашивает canRead() повторно в том же запросе
		if ($userId > 0 && $this->isWorkflowTopic() && Loader::includeModule('bizproc'))
		{
			return $this->canReadOverrideCache[$userId] = true;
		}

		return $this->canReadOverrideCache[$userId] = parent::canRead($userId);
	}

	/** Тема с XML_ID "WF_..." — комментарий бизнес-процесса. */
	private function isWorkflowTopic(): bool
	{
		if ($this->isWorkflowTopic !== null)
		{
			return $this->isWorkflowTopic;
		}

		$xmlId = $this->getTopicXmlId();

		return $this->isWorkflowTopic = ($xmlId !== '' && str_starts_with($xmlId, 'WF_'));
	}

	/** XML_ID темы: через кеш ядра, при недоступности метода — запросом по форуму. */
	private function getTopicXmlId(): string
	{
		$entityId = (int)$this->entityId;
		if ($entityId <= 0)
		{
			return '';
		}

		try
		{
			$data = $this->getDataToCheck($entityId);
			if (is_array($data) && !empty($data[1]['XML_ID']))
			{
				return (string)$data[1]['XML_ID'];
			}
		}
		catch (\Throwable $e)
		{
		}

		if (!Loader::includeModule('forum'))
		{
			return '';
		}

		$message = MessageTable::getList([
			'select' => ['TOPIC_ID'],
			'filter' => ['=ID' => $entityId],
			'limit' => 1,
		])->fetch();

		$topicId = (int)($message['TOPIC_ID'] ?? 0);
		if ($topicId <= 0)
		{
			return '';
		}

		$topic = TopicTable::getList([
			'select' => ['XML_ID'],
			'filter' => ['=ID' => $topicId],
			'limit' => 1,
		])->fetch();

		return (string)($topic['XML_ID'] ?? '');
	}
}
