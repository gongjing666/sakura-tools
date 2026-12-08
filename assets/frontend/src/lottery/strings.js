/**
 * Last-resort copy. The payload always carries strings; these keys only keep
 * the island readable when a key is missing after an upgrade.
 */

export const fallbackStrings = {
	loading: '正在抽奖…',
	requestFailed: '抽奖失败，请稍后再试。',
	networkFailed: '网络请求失败，请稍后重试。',
	dialogKnow: '知道了',
	claimSuccess: '领取信息已提交。',
	claimVirtualTitle: '填写接收信息',
	claimAccount: '接收账号',
	claimAccountHint: 'QQ / 邮箱 / 平台账号，用于发放虚拟奖品',
	claimNote: '补充说明（可选）',
	claimNoteHint: '例如：加好友时请备注用户名',
	claimVirtualSubmit: '提交接收信息',
	claimVirtualSuccess: '接收信息已提交。',
	revealing: '正在揭晓…',
	needLogin: '请先登录后再抽奖。',
	skip: '跳过动画',
};

export function pickStrings( strings ) {
	return { ...fallbackStrings, ...( strings || {} ) };
}
