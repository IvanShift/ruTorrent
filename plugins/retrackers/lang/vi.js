/*
 * PLUGIN RETRACKERS
 *
 * Vietnamese language file.
 *
 * Author: Ta Xuan Truong (truongtx8 AT gmail DOT com)
 */

 theUILang.retrackers		= "Đổi máy theo dõi";
 theUILang.retrackersAdd	= "Thêm thông báo";
 theUILang.retrackersDel	= "Bỏ thông báo";
 theUILang.dontAddToPrivate	= "Không áp dụng với torrent riêng tư";
 theUILang.addToBegin		= "Thêm thông báo từ đầu danh sách máy theo dõi";
 theUILang.retrackersEnqueueRefusals	= "Đổi máy theo dõi: bộ lưu trữ phiên đã từ chối đưa %s torrent vào hàng đợi. Hãy sửa bộ lưu trữ phiên, sau đó chạy %s trên máy chủ để xem các torrent đủ điều kiện và chạy lại lệnh với --apply. Siêu dữ liệu của các torrent hiện có được giữ nguyên.";
 theUILang.retrackersTerminalJobs	= "Đổi máy theo dõi: Số tác vụ trong hàng đợi đã hết lượt thử lại: %s. Các tác vụ này sẽ không được tự động thử lại nữa. Sau khi khắc phục nguyên nhân, chạy %s trên máy chủ để xem danh sách. Để đặt lại một tác vụ, chạy lại lệnh với mã băm tương ứng trong danh sách và tùy chọn --apply.";

 theUILang.retrackersSuppress	= "Không gửi thông báo đến các trình theo dõi khớp mẫu";
 theUILang.retrackersSuppressPatterns	= "Mẫu URL của các trình theo dõi cần tắt";
 theUILang.retrackersSuppressFailed	= "Không áp dụng được tùy chọn tắt trình theo dõi.";
 theUILang.retrackersSuppressAmbiguous	= "Một số bản sao của cùng một tracker đang bật, số khác đang tắt. Xem nhật ký để biết chi tiết. Hãy tắt tất cả bản sao, xóa mục trùng lặp hoặc thay đổi nội dung trường “Mẫu URL của các trình theo dõi cần tắt”.";
 theUILang.retrackersSuppressBusy	= "Retrackers đang cập nhật torrent; chưa lưu cài đặt. Hãy thử lại sau giây lát.";
 theUILang.retrackersSettingsBusy	= "Một lần lưu cài đặt Retrackers khác đang diễn ra; chưa lưu cài đặt. Hãy thử lại sau giây lát.";
 theUILang.retrackersSuppressRestart	= "Sau khi khởi động lại rTorrent, các torrent được thêm trước khi mở lại ruTorrent, hoặc trước khi php/initplugins.php chạy nếu rTorrent khởi chạy nó, sẽ gửi thông báo đến các trình theo dõi khớp mẫu cho đến lúc đó.";

thePlugins.get("retrackers").langLoaded();
