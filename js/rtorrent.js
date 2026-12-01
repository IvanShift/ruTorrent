/*
 *      Link to rTorrent.
 *
 */

/**
 * @typedef {Object} StatusMask
 * @property {number} started
 * @property {number} paused
 * @property {number} checking
 * @property {number} hashing
 * @property {number} error
 */

/** @type {StatusMask} */
var dStatus = { started : 1, paused : 2, checking : 4, hashing : 8, error : 16 };

var theRequestManager =
{
	aliases: {},
	torrents: {},
	torrentNames: Object.create(null),
	torrentPaths: Object.create(null),
	torrentLabels: Object.create(null),
	labelPaths: {},
	cid: 0,
        trt:
        {
		commands:
		[
			"d.get_hash=", "d.is_open=", "d.is_hash_checking=", "d.is_hash_checked=", "d.get_state=",
			"d.get_name=", "d.get_size_bytes=", "d.get_completed_chunks=", "d.get_size_chunks=", "d.get_bytes_done=",
			"d.get_up_total=", "d.get_ratio=", "d.get_up_rate=", "d.get_down_rate=", "d.get_chunk_size=",
			"d.get_custom1=", "d.get_peers_accounted=", "d.get_peers_not_connected=", "d.get_peers_connected=", "d.get_peers_complete=",
			"d.get_left_bytes=", "d.get_priority=", "d.get_state_changed=", "d.get_skip_total=", "d.get_hashing=",
			"d.get_chunks_hashed=", "d.get_base_path=", "d.get_creation_date=", "d.get_tracker_size=", "d.is_active=",
			"d.get_message=", "d.get_custom2=", "d.get_free_diskspace=", "d.is_private=", "d.is_multi_file=",
			"d.is_partially_done="
		],
		handlers: []
	},
	trk:
	{
		commands:
		[
		        "t.get_url=", "t.get_type=", "t.is_enabled=", "t.get_group=", "t.get_scrape_complete=",
			"t.get_scrape_incomplete=", "t.get_scrape_downloaded=",
			"t.get_normal_interval=", "t.get_scrape_time_last="
		],
		handlers: []
	},
	fls:
	{
		commands:
		[
			"f.get_path=", "f.get_completed_chunks=", "f.get_size_chunks=", "f.get_size_bytes=", "f.get_priority="
		],
		handlers: []
	},
	prs:
	{
		commands:
		[
			"p.get_id=", "p.get_address=", "p.get_client_version=", "p.is_incoming=", "p.is_encrypted=",
			"p.is_snubbed=", "p.get_completed_percent=", "p.get_down_total=", "p.get_up_total=", "p.get_down_rate=",
			"p.get_up_rate=", "p.get_id_html=", "p.get_peer_rate=", "p.get_peer_total=", "p.get_port="
		],
		handlers: []
	},
	ttl:
	{
		commands:
		[
			"get_up_total", "get_down_total", "get_upload_rate", "get_download_rate"
		],
		handlers: []
	},
	opn:
	{
		commands:
		[
			"network.http.current_open", "network.open_sockets"
		],
		handlers: []
	},
	prp:
	{
		commands:
		[
			"d.get_peer_exchange", "d.get_peers_max", "d.get_peers_min", "d.get_tracker_numwant", "d.get_uploads_max",
			"d.is_private", "d.get_connection_seed"
		],
		handlers: []
	},
	stg:
	{
		commands:
		[
			"check_hash", "bind", "dht_port", "directory", "download_rate",
			"hash_interval", "hash_max_tries", "hash_read_ahead", "http_cacert", "http_capath",
			"http_proxy", "ip", "max_downloads_div", "max_downloads_global", "max_file_size",
			"max_memory_usage", "max_open_files", "max_open_http", "max_peers", "max_peers_seed",
			"max_uploads", "max_uploads_global", "min_peers_seed", "min_peers", "peer_exchange",
			"port_open", "upload_rate", "port_random", "port_range", "preload_min_size",
			"preload_required_rate", "preload_type", "proxy_address", "receive_buffer_size", "safe_sync",
			"scgi_dont_route", "send_buffer_size", "session", "session_lock", "session_on_completion",
			"split_file_size", "split_suffix", "timeout_safe_sync", "timeout_sync", "tracker_numwant",
			"use_udp_trackers", "max_uploads_div", "max_open_sockets"
		],
		handlers: []
	},
	init: function()
	{
	        var self = this;
		$.each( ["trt","trk", "fls", "prs", "ttl", "opn", "prp", "stg"], function(ndx,cmd)
		{
			self[cmd].count = self[cmd].commands.length;
		});
	},
	addRequest: function( system, command, responseHandler )
	{
		this[system].handlers.push( { ndx: command ? this[system].commands.length : null, response: responseHandler } );
		if(command)
		        this[system].commands.push(command);
	        return(this[system].handlers.length-1);
	},
	onResponse: function(reqType, values, ...args)
	{
		// call all handlers for the response type with response data
		for (const handler of this[reqType].handlers) {
			if (handler)
				handler.response(...args, (handler.ndx===null) ? null : values[handler.ndx]);
		}
	},
	removeRequest: function( system, id )
	{
		this[system].handlers[id] = null;
	},
	map: function(cmd,no)
	{
		if(!$type(no))
		{
			var add = '';
			if(cmd.length && (cmd[cmd.length-1]=='='))
			{
				cmd = cmd.substr(0,cmd.length-1);
				add = '=';
			}
			return(this.aliases[cmd] ? this.aliases[cmd].name+add : cmd+add);
		}
		return( this.map(this[cmd].commands[no]) );
	},
	// See rTorrentSettings::getSocketAllocCategory() in php/settings.php.
	getSocketAllocCategory: function( name )
	{
		if(theWebUI.systemInfo.rTorrent.iVersion<0x1013)
			return(null);
		if(name=="nmax_open_files")
			return("files");
		if(name=="nmax_open_http")
			return("http");
		return(null);
	},
	patchCommand: function( cmd, name )
	{
		if(this.aliases[name] && this.aliases[name].prm)
			cmd.addParameter("string","");
	},
	patchRequest: function( commands )
	{
		for( var i in commands )
		{
			var cmd = commands[i];
			var prefix = '';
			if(cmd.command.indexOf('t.') === 0)
				prefix = ':t';
			else
			if(cmd.command.indexOf('p.') === 0)
				prefix = ':p';
			else
			if(cmd.command.indexOf('f.') === 0)
				prefix = ':f';
			if(prefix &&
				(cmd.params.length>1) &&
				(cmd.command.indexOf('.multicall')<0) &&
				(cmd.params[0].value.indexOf(':') < 0))
			{
				cmd.params[0].value = cmd.params[0].value+prefix+cmd.params[1].value;
				cmd.params.splice( 1, 1 );
			}
		}
	}
};

theRequestManager.init();

function rXMLRPCCommand( cmd )
{
	this.command = theRequestManager.map(cmd);
	this.params = new Array();
	theRequestManager.patchCommand( this, cmd );
}

rXMLRPCCommand.prototype.addParameter = function(aType,aValue)
{
	this.params.push( {type : aType, value : aValue} );
}

// The text of an XMLRPC <i8> for a number or a numeric string, rounded half
// away from zero as php/xmlrpc.php rounds it, or null if it is not a finite
// number within 64 bits. "1.5", "1e400" or "abc" written into an <i8> as they
// stand is not an integer, and the daemon cannot read the request.
function xmlrpcInteger(value)
{
	var n = NaN;
	if(typeof(value) == "number")
		n = value;
	else
	if((typeof(value) == "string") && (value.trim() !== ""))
		n = Number(value);
	if(!isFinite(n))
		return(null);
	n = (n<0) ? -Math.round(-n) : Math.round(n);
	// -2^63 and 2^63 are exact as doubles; the largest below 2^63 is 2^63-1024.
	if((n < -9223372036854775808) || (n >= 9223372036854775808))
		return(null);
	return(n.toFixed(0));
}

function rTorrentStub( URI )
{
	this.action = "none";
	this.hashes = new Array();
	this.ss = new Array();
	this.vs = new Array();
	this.listRequired = false;
	this.content = null;
	this.mountPoint = theURLs.XMLRPCMountPoint;
	this.faultString = [];
	/* Remove 'charset=UTF-8' due to bug in rtorrent.
	 * https://github.com/Novik/ruTorrent/issues/2879
	 * https://github.com/rakshasa/rtorrent/issues/1444#issuecomment-2847868158
	 */
	this.contentType = "text/xml";
	this.dataType = "xml";
	this.method = "POST";
	this.ifModified = false;
	this.cache = false;

	var loc = URI.indexOf("?");
	if(loc>=0)
		URI = URI.substr(loc);
	this.URI = URI;
	if(URI.indexOf("?list=1")==0)
	{
		this.action = "list";
	}
	else
	{
		var vars = URI.split("&");
		for(var i=0; i<vars.length; i++)
		{
			var parts = vars[i].split("=");
			if(parts[0]=="?action")
				this.action = parts[1];
			else
			if(parts[0]=="hash")
				this.hashes.push(parts[1]);
			else
			if(parts[0]=="s" || parts[0]=="p")
				this.ss.push(parts[1]);
			else
			if(parts[0]=="v" || parts[0]=="f")
				this.vs.push(parts[1]);
			else
			if(parts[0]=="list")
				this.listRequired = true;
		}
	}
	this.commands = new Array();
	if(eval('typeof(this.'+this.action+') != "undefined"'))
		eval("this."+this.action+"()");
	this.commandOffset = 0;
	theRequestManager.patchRequest( this.commands );
	if(this.commands.length>0)
		this.makeNextMultiCall();
}

rTorrentStub.prototype.getfiles = function()
{
	// The server can match legacy path bytes to the torrent's UTF-8 names.
	// It appends their labels after every requested column, as the httprpc
	// plugin asks; this route serves the WebUI when that plugin is off.
	postHttprpcMode(this, "fls");
	this.content += "&names=1";
	this.fileNameIndex = theRequestManager.fls.commands.length;
}

rTorrentStub.prototype.getpeers = function()
{
	var cmd = new rXMLRPCCommand("p.multicall");
	cmd.addParameter("string",this.hashes[0]);
	cmd.addParameter("string","");
	for( var i in theRequestManager.prs.commands )
		cmd.addParameter("string",theRequestManager.map("prs",i));
	this.commands.push( cmd );
}

rTorrentStub.prototype.getTrackerStatusCommands = function()
{
	// The optional getters follow the existing plugin fields in both gateways.
	this.trackerStatusOffset = theRequestManager.trk.commands.length;
	this.trackerStatusCommands = theWebUI.systemInfo?.rTorrent?.trackerStatusCommands ?? [];
	return this.trackerStatusCommands.map((name) => name + "=");
}

// A daemon replaced by an older build while the page is open lacks getters it
// listed at load, or the proxy refuses them for the older daemon version. Drop
// them for the rest of the page and retry the plain tracker request once.
rTorrentStub.prototype.dropTrackerStatusCommands = function(fault)
{
	const commands = this.trackerStatusCommands;
	if ((this.action !== "gettrackers") || !commands?.length || (typeof fault !== "string"))
		return(false);
	const lower = fault.toLowerCase();
	const missing = (fault.includes("does not exist") && commands.some((name) => fault.includes('"' + name + '"'))) ||
		commands.some((name) =>
			lower.includes("method '" + name.toLowerCase() + "' not defined") ||
			fault.includes("Refused: this server does not allow " + name + " on this connection.")) ||
		fault.includes("The command 't.multicall' was rejected by this server.");
	if (!missing)
		return(false);
	theWebUI.systemInfo.rTorrent.trackerStatusCommands = [];
	return(true);
}

rTorrentStub.prototype.gettrackers = function()
{
	var cmd = new rXMLRPCCommand("t.multicall");
	cmd.addParameter("string",this.hashes[0]);
	cmd.addParameter("string","");
	for( var i in theRequestManager.trk.commands )
		cmd.addParameter("string",theRequestManager.map("trk",i));
	for(const command of this.getTrackerStatusCommands())
		cmd.addParameter("string", command);
	this.commands.push( cmd );
}

rTorrentStub.prototype.getalltrackers = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("t.multicall");
		cmd.addParameter("string",this.hashes[i]);
		cmd.addParameter("string","");
		for( var j in theRequestManager.trk.commands )
			cmd.addParameter("string",theRequestManager.map("trk",j));
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.settrackerstate = function()
{
	// The raw XMLRPC proxy refuses t.is_enabled.set on 0.9.8 and cannot carry
	// the trusted session save beside it on 0.16. The validated server-side
	// mode switches the trackers and saves the download, even with the httprpc
	// JavaScript disabled.
	postHttprpcMode(this, "trkstate");
}

rTorrentStub.prototype.list = function()
{
	// Title metadata is resolved before legacy daemon bytes are encoded as JSON.
	postHttprpcMode(this, "list");
	if(theRequestManager.cid)
		this.content += "&cid="+theRequestManager.cid;
	for(var i=theRequestManager.trt.count; i<theRequestManager.trt.commands.length; i++)
		this.content += "&cmd="+encodeURIComponent(theRequestManager.map("trt",i));
	if(!theWebUI.settings["webui.needmessage"])
		this.content += "&nomsg=1";
}

rTorrentStub.prototype.setuisettings = function()
{
	// encodeURIComponent is called inside webui.js to avoid injection
	this.content = "v="+this.vs[0];
	this.mountPoint = theURLs.SetSettingsURL;
	this.contentType = "application/x-www-form-urlencoded";
	this.dataType = "text";
}

rTorrentStub.prototype.getuisettings = function()
{
	this.mountPoint = theURLs.GetSettingsURL;
	this.dataType = "json";
	this.method = 'GET';
}

rTorrentStub.prototype.getplugins = function()
{
	this.mountPoint = theURLs.GetPluginsURL;
	this.dataType = "script";
	this.cache = true;
	this.method = 'GET';
}

rTorrentStub.prototype.doneplugins = function()
{
	this.mountPoint = theURLs.GetDonePluginsURL;
	this.dataType = "script";
	this.content = "cmd="+encodeURIComponent(this.ss[0]);
	this.contentType = "application/x-www-form-urlencoded";
	for(var i=0; i<this.hashes.length; i++)
		this.content += ("&plg="+encodeURIComponent(this.hashes[i]));
}

function setHttprpcModeBody(stub, mode, encodeHashes)
{
	stub.dataType = "json";
	stub.contentType = "application/x-www-form-urlencoded";
	stub.content = "mode="+mode;
	for(var i=0; i<stub.hashes.length; i++)
		stub.content += "&hash="+(encodeHashes ? encodeURIComponent(stub.hashes[i]) : stub.hashes[i]);
	for(i=0; i<stub.vs.length; i++)
		// The directory input supplies a canonical byte key, already encoded once.
		stub.content += "&v="+((mode === "setsettings" && stub.ss[i] === "sdirectory")
			? stub.vs[i] : encodeURIComponent(stub.vs[i]));
	for(i=0; i<stub.ss.length; i++)
		stub.content += "&s="+encodeURIComponent(stub.ss[i]);
	if($type(theRequestManager[mode]))
		for(i=theRequestManager[mode].count; i<theRequestManager[mode].commands.length; i++)
			stub.content += "&cmd="+encodeURIComponent(theRequestManager.map(mode,i));
}

function postHttprpcMode(stub, mode)
{
	stub.mountPoint = "plugins/httprpc/action.php";
	setHttprpcModeBody(stub, mode, true);
}

rTorrentStub.prototype.recheck = function()
{
	// The raw XMLRPC proxy's untrusted d.check_hash route does not start a
	// check on supported rtorrent versions.
	postHttprpcMode(this, "recheck");
}

rTorrentStub.prototype.setsettings = function()
{
	for(var i=0; i<this.ss.length; i++)
		if(this.ss[i] === "sdirectory" || this.ss[i] === "sdownload_rate" || this.ss[i] === "supload_rate" ||
			theRequestManager.getSocketAllocCategory(this.ss[i])!==null)
		{
			// The server preserves byte paths, remembers accepted rates and
			// restores staged socket bounds if adjust_alloc refuses.
			postHttprpcMode(this, "setsettings");
			return;
		}
	for(i=0; i<this.vs.length; i++)
	{
		var prmType = "string";
		var prm = this.vs[i];
		if(this.ss[i].charAt(0)=='n')
		{
			prmType = "i8";
			// Empty stays empty, and so does a value with no integer text:
			// the daemon refuses an empty <i8> as a fault, which is the
			// outcome such a value should have.
			if((prm !== "") && (this.ss[i]!="ndht"))
			{
				var text = xmlrpcInteger(prm);
				prm = (text===null) ? "" : text;
			}
		}
		var cmd = null;
		if(this.ss[i]=="ndht")
		{
			if(prm==0)
				prm = "disable";
			else
				prm = "auto";
			prmType = "string";
			cmd = new rXMLRPCCommand('dht.mode.set');
			cmd.addParameter("string",'');
		}
		else
			cmd = new rXMLRPCCommand('set_'+this.ss[i].substr(1));
		cmd.addParameter(prmType,prm);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.finishSetsettingsFailure = function()
{
	if($type(this.onSetsettingsFailure)=="function")
	{
		var callback = this.onSetsettingsFailure;
		this.onSetsettingsFailure = null;
		callback();
	}
}

rTorrentStub.prototype.finishXMLFailure = function()
{
	if($type(this.onXMLFailure)=="function")
	{
		var callback = this.onXMLFailure;
		this.onXMLFailure = null;
		callback();
	}
}

rTorrentStub.prototype.finishIndeterminateFailure = function()
{
	if($type(this.onIndeterminateFailure)=="function")
	{
		var callback = this.onIndeterminateFailure;
		this.onIndeterminateFailure = null;
		callback();
		return(true);
	}
	return(false);
}

rTorrentStub.prototype.setsettingsParseXML = function(xml)
{
	if(this.isError())
		this.finishSetsettingsFailure();
	return(xml);
}

rTorrentStub.prototype.getsettings = function()
{
	// PHP can retain directory bytes beside a display value before JSON encoding.
	postHttprpcMode(this, "stg");
}

rTorrentStub.prototype.start = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("d.open");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
		cmd = new rXMLRPCCommand("d.start");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
	}
	this.saveSessions();
}

rTorrentStub.prototype.stop = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("d.stop");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
		cmd = new rXMLRPCCommand("d.close");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
	}
	this.saveSessions();
}

rTorrentStub.prototype.updateTracker = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("d.tracker_announce");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.pause = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("d.stop");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
	}
	this.saveSessions();
}

rTorrentStub.prototype.unpause = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("d.start");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
	}
	this.saveSessions();
}

rTorrentStub.prototype.remove = function()
{
	// The trusted server route preserves rtorrent's download.erased event.
	postHttprpcMode(this, "remove");
}

rTorrentStub.prototype.dsetprio = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("d.set_priority");
		cmd.addParameter("string",this.hashes[i]);
		cmd.addParameter("i4",this.vs[0]);
		this.commands.push( cmd );
	}
	this.saveSessions();
}

rTorrentStub.prototype.setprio = function()
{
	// The raw XMLRPC proxy refuses f.priority.set beside the trusted
	// d.update_priorities, and cannot carry the session save either. The
	// validated server-side mode sets the file priorities and saves the
	// download, even with the httprpc JavaScript disabled.
	postHttprpcMode(this, "setprio");
}

rTorrentStub.prototype.setprioritize = function()
{
	for(var i=0; i<this.vs.length; i++)
	{
		switch(this.ss[0])
		{
			case '0':
			{
				var cmd = new rXMLRPCCommand( "f.prioritize_first.disable" );
				cmd.addParameter("string",this.hashes[0]+":f"+this.vs[i]);
				this.commands.push( cmd );
				cmd = new rXMLRPCCommand( "f.prioritize_last.disable" );
				cmd.addParameter("string",this.hashes[0]+":f"+this.vs[i]);
				this.commands.push( cmd );
				break;
			}
			case '1':
			{
				cmd = new rXMLRPCCommand( "f.prioritize_first.enable" );
				cmd.addParameter("string",this.hashes[0]+":f"+this.vs[i]);
				this.commands.push( cmd );
				cmd = new rXMLRPCCommand( "f.prioritize_last.disable" );
				cmd.addParameter("string",this.hashes[0]+":f"+this.vs[i]);
				this.commands.push( cmd );
				break;
			}
			case '2':
			{
				cmd = new rXMLRPCCommand( "f.prioritize_first.disable" );
				cmd.addParameter("string",this.hashes[0]+":f"+this.vs[i]);
				this.commands.push( cmd );
				cmd = new rXMLRPCCommand( "f.prioritize_last.enable" );
				cmd.addParameter("string",this.hashes[0]+":f"+this.vs[i]);
				this.commands.push( cmd );
				break;
			}
		}
	}
	cmd = new rXMLRPCCommand("d.update_priorities");
	cmd.addParameter("string",this.hashes[0]);
	this.commands.push( cmd );
	this.saveSessions();
}

rTorrentStub.prototype.setlabel = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("d.set_custom1");
		cmd.addParameter("string",this.hashes[i]);
		cmd.addParameter("string",this.vs[0]);
		this.commands.push( cmd );
	}
	this.saveSessions();
}

// rTorrent keeps a download's label and other custom fields, priority, state,
// file priorities, tracker switches, views and throttle in its session files
// and writes them only when something saves the download. After a change from
// the WebUI only its periodic session.save did, so a crash or `docker kill`
// before it lost the change (ACC-OWN-A-02, R4-NF-2). An action that changes
// such a setting calls this after building its commands: each selected
// download is saved once, the way session.save saves it (d.save_resume). The
// server half is rXMLRPCRequest::addSessionSaves().
rTorrentStub.prototype.saveSessions = function()
{
	if(!this.commands.length)
		return;
	var saved = {};
	for(var i=0; i<this.hashes.length; i++)
	{
		if(saved[this.hashes[i]])
			continue;
		saved[this.hashes[i]] = true;
		var cmd = new rXMLRPCCommand("d.save_resume");
		cmd.addParameter("string",this.hashes[i]);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.gettotal = function()
{
	for(var i in theRequestManager.ttl.commands)
		this.commands.push( new rXMLRPCCommand(theRequestManager.ttl.commands[i]) );
}

rTorrentStub.prototype.getopen = function()
{
	this.commands = this.commands.concat(
		theRequestManager.opn.commands.map(cmd => new rXMLRPCCommand(cmd))
	);
	if (theWebUI.systemInfo.rTorrent.apiVersion >= 11)
		this.commands.push(new rXMLRPCCommand('network.open_files'));
}

rTorrentStub.prototype.getprops = function()
{
	for(var i in theRequestManager.prp.commands)
	{
		var cmd = new rXMLRPCCommand(theRequestManager.prp.commands[i]);
		cmd.addParameter("string",this.hashes[0]);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.setprops = function()
{
	// The raw XMLRPC proxy refuses branch and untrusted setters. Use the
	// validated server-side mode, even with the httprpc JavaScript disabled.
	postHttprpcMode(this, "setprops");
}

rTorrentStub.prototype.setulrate = function()
{
	postHttprpcMode(this, "setul");
}

rTorrentStub.prototype.setdlrate = function()
{
	postHttprpcMode(this, "setdl");
}

rTorrentStub.prototype.snub = function()
{
	for(var i=0; i<this.vs.length; i++)
	{
		var cmd = new rXMLRPCCommand("p.snubbed.set");
		cmd.addParameter("string",this.hashes[0]+":p"+this.vs[i]);
                cmd.addParameter("i4",1);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.unsnub = function()
{
	for(var i=0; i<this.vs.length; i++)
	{
		var cmd = new rXMLRPCCommand("p.snubbed.set");
		cmd.addParameter("string",this.hashes[0]+":p"+this.vs[i]);
                cmd.addParameter("i4",0);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.ban = function()
{
	for(var i=0; i<this.vs.length; i++)
	{
		var cmd = new rXMLRPCCommand("p.banned.set");
		cmd.addParameter("string",this.hashes[0]+":p"+this.vs[i]);
                cmd.addParameter("i4",1);
		this.commands.push( cmd );
		cmd = new rXMLRPCCommand("p.disconnect");
		cmd.addParameter("string",this.hashes[0]+":p"+this.vs[i]);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.kick = function()
{
	for(var i=0; i<this.vs.length; i++)
	{
		var cmd = new rXMLRPCCommand("p.disconnect");
		cmd.addParameter("string",this.hashes[0]+":p"+this.vs[i]);
		this.commands.push( cmd );
	}
}

rTorrentStub.prototype.addpeer = function()
{
	var cmd = new rXMLRPCCommand("add_peer");
	cmd.addParameter("string",this.hashes[0]);
	cmd.addParameter("string",decodeURIComponent(this.vs[0]));
	this.commands.push( cmd );
}

rTorrentStub.prototype.createqueued = function()
{
	for(var i=0; i<this.hashes.length; i++)
	{
		var cmd = new rXMLRPCCommand("f.multicall");
		cmd.addParameter("string",this.hashes[i]);
		cmd.addParameter("string","");
		cmd.addParameter("string",theRequestManager.map("f.set_create_queued=")+'0');
		cmd.addParameter("string",theRequestManager.map("f.set_resize_queued=")+'0');
		this.commands.push( cmd );
	}

}

// The download a command acts on: its first parameter names it, alone or, once
// patchRequest() has joined a file, tracker or peer index to it, as "<hash>:fN".
function commandHash(cmd)
{
	var value = cmd.params.length ? cmd.params[0].value : null;
	var match = (typeof(value) == "string") ? value.match(/^([0-9A-Fa-f]{40})(?::|$)/) : null;
	return(match ? match[1] : null);
}

// A response handler reads this.hashes as the downloads the part it answers
// covers, each once, as its commands name them: getalltrackers keys its result
// by them, and plugins/extratio rechecks them after a label. A part is not the
// selection indexed by command number: start, stop, ban, setprio and setlabel
// send more than one command per download.
rTorrentStub.prototype.makeNextMultiCall = function()
{
	this.content = '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>';
	var owner = null;
	if(this.commandOffset == this.commands.length - 1)
	{
		var cmd = this.commands[this.commandOffset++];
		owner = commandHash(cmd);
		if(owner !== null)
			this.hashes = [owner];
	        this.content+=(cmd.command+'</methodName><params>');
	        for(var i=0; i<cmd.params.length; i++)
	        {
	        	var prm = cmd.params[i];
			this.content += ('<param><value><'+prm.type+'>'+prm.value+
				'</'+prm.type+'></value></param>');
	        }
	        cmd = null;
	}
	else
	{
		// fragmentation of xml command (Content-Length must be <2MB for rtorrent 0.9.8)
		var maxContentSize = 2 << (20 + 3*(theWebUI.systemInfo.rTorrent.apiVersion>=11));
		this.content+='system.multicall</methodName><params><param><value><array><data>';
		this.hashes = [];
		var named = {};
		var first = this.commandOffset;
		for(; this.commandOffset < this.commands.length; this.commandOffset++)
		{
			cmd = this.commands[this.commandOffset];
			var cmd_string=('<value><struct><member><name>methodName</name><value><string>'+
				cmd.command+'</string></value></member><member><name>params</name><value><array><data>');
			for(var j=0; j<cmd.params.length; j++)
			{
				prm = cmd.params[j];
				cmd_string += ('<value><'+prm.type+'>'+
					prm.value+'</'+prm.type+'></value>');
			}
			cmd_string+="</data></array></value></member></struct></value>";
			if (this.commandOffset > first && this.content.length + cmd_string.length + 31 + 22 > maxContentSize)
				break;
			this.content+=cmd_string;
			owner = commandHash(cmd);
			if((owner !== null) && !named[owner])
			{
				named[owner] = true;
				this.hashes.push(owner);
			}
			cmd_string = null;
			cmd = null;
		}
		this.content+='</data></array></value></param>';
	}
	this.content += '</params></methodCall>';
}

rTorrentStub.prototype.getXMLValue = function(values,i)
{
        var ret = "";
	if(values && values.length && (values.length>i))
	{
		var value = values[i];
		var el = value.childNodes[0];
		while(!el.tagName)
			el = el.childNodes[0];
		ret = $type(el.textContent) ? el.textContent.trim() :
			el.childNodes.length ?
			el.childNodes[0].data : "";
	}
	return((ret==null) ? "" : ret);
}

rTorrentStub.prototype.processAction = function(actionSuffix, data)
{
	const parseFunc = this.action+actionSuffix;
	return parseFunc in this ? this[parseFunc](data) : data;
}

// An XMLRPC fault delivered with an error status names the reason in faultString.
// The envelope around it is not something to show a person, so hand back the
// sentence; a body that is not a fault is returned as it came.
function getXMLRPCFaultString(text)
{
	if((typeof(text) != "string") || (text.indexOf("faultString") < 0))
		return(text);
	var doc = null;
	try { doc = $.parseXML(text); } catch(e) { return(text); }
	if(!doc)
		return(text);
	var names = doc.getElementsByTagName("name");
	for(var i=0; i<names.length; i++)
		if(names[i].childNodes[0] && (names[i].childNodes[0].data == "faultString"))
		{
			var values = names[i].parentNode.getElementsByTagName("value");
			if(values.length)
				return($(values[0]).text());
		}
	return(text);
}

// plugins/httprpc/action.php names the daemon's state in X-rTorrent-State on the
// one answer that establishes it, and says "unreachable" there. Reading it out of
// band leaves the sentence in the body to the reader, in whatever language it is
// written, and tells that answer apart from every other 500 a door can send.
function rTorrentStateHeader(jqXHR)
{
	return(jqXHR.getResponseHeader("X-rTorrent-State"));
}

rTorrentStub.prototype.getResponse = function(data)
{
	var ret = "";
	let responseData = data;
	if(this.dataType=="xml")
	{
		if(!data)
			return(ret);
		var fault = data.getElementsByTagName('fault');
		if(fault && fault.length)
		{
			var names = data.getElementsByTagName('value');
			this.faultString.push("XMLRPC Error: "+this.getXMLValue(names,2)+" ["+this.action+"]");
			this.xmlRPCFault = true;
		}
		else
		{
			names = data.getElementsByTagName('name');
			if(names)
			{
				var memberFaults = [];
				for(var i=0; i<names.length; i++)
					if(names[i].childNodes[0].data=="faultString")
					{
						var values = names[i].parentNode.getElementsByTagName('value');
						memberFaults.push(this.getXMLValue(values,0));
					}
				if((this.action=="setsettings") && memberFaults.length)
				{
					var message = memberFaults[0];
					if(memberFaults.length>1)
						message+=" ("+(memberFaults.length-1)+" additional member fault"+
							((memberFaults.length>2) ? "s" : "")+")";
					this.faultString.push("XMLRPC Error: "+message+" ["+this.action+"]");
				}
				else
					for(var j=0; j<memberFaults.length; j++)
						this.faultString.push("XMLRPC Error: "+memberFaults[j]+" ["+this.action+"]");
			}
		}
		if(!this.xmlRPCFault)
			responseData = this.processAction('ParseXML', responseData);
	}
	if(!this.isError())
		ret = this.processAction('Response', responseData);
	return(ret);
}

rTorrentStub.prototype.getXMLValues = function(xml, step=1, offset=0)
{
	const datas = xml.getElementsByTagName('data');
	const dataValues = [];
	for (const data of datas) {
		const xmlValues = data.getElementsByTagName('value');
		const values = [];
		for (let i = offset; i < xmlValues.length; i+=step) {
			let el = xmlValues[i].childNodes[0];
			while(!el.tagName)
					el = el.childNodes[0];
			values.push( 'textContent' in el ? el.textContent.trim() :
					(el.childNodes.length ? el.childNodes[0].data : ''))
		}
		dataValues.push(values);
	}
	return dataValues;
}

rTorrentStub.prototype.setprioResponse = function(xml)
{
	return(this.hashes[0]);
}

rTorrentStub.prototype.setprioritizeResponse = function(xml)
{
	return(this.hashes[0]);
}

rTorrentStub.prototype.getpropsParseXML = function(xml)
{
	return this.getXMLValues(xml, 2, 1)[0];
}

rTorrentStub.prototype.getpropsResponse = function(values)
{
	var ret = {};
	var hash = this.hashes[0];
	ret[hash] =
	{
		pex: (values[5]!='0') ? -1 : values[0],
		peers_max: values[1],
		peers_min: values[2],
		tracker_numwant: values[3],
		ulslots: values[4],
		superseed: (values[6]=="initial_seed") ? 1 : 0
	};
	theRequestManager.onResponse('prp', values, hash, ret);
	return(ret);
}


rTorrentStub.prototype.gettotalParseXML = function(xml)
{
	return this.getXMLValues(xml, 2, 1)[0];
}

rTorrentStub.prototype.gettotalResponse = function(values)
{
	const ret = { UL: iv(values[0]), DL: iv(values[1]), rateUL: iv(values[2]), rateDL: iv(values[3]) };
	theRequestManager.onResponse('ttl', values, ret);
	return( ret );
}

rTorrentStub.prototype.getopenParseXML = function(xml)
{
	const values = this.getXMLValues(xml, 2, 1)[0];
	if (theWebUI.systemInfo.rTorrent.apiVersion < 11)
		values.push(-1);
	return values;
}

rTorrentStub.prototype.getopenResponse = function(values)
{
	const ret = { http: iv(values[0]), sock: iv(values[1]), fd: iv(values[values.length-1]) };
	theRequestManager.onResponse('opn', values, ret);
	return( ret );
}


rTorrentStub.prototype.getsettingsParseXML = function(xml)
{
	// map values as in plugins/httprpc/action.php
	const xmlValues = xml.getElementsByTagName('data')[0].getElementsByTagName('value');
	const offset = 2;
	const dhtInactiveValueNames = ['active', 'dht', 'throttle'];
	const dhtActiveValueNames = ['active', 'buckets', 'bytes_read', 'bytes_written', 'cycle', 'dht', 'errors_caught', 'errors_received', 'nodes', 'peers', 'peers_max', 'queries_received', 'queries_sent', 'replies_received', 'throttle', 'torrents'];

	const dht_active = this.getXMLValue(xmlValues, offset);
	const dhtValueNames = dht_active!='0' ? dhtActiveValueNames : dhtInactiveValueNames;
	const dht = this.getXMLValue(xmlValues, offset + dhtValueNames.indexOf('dht'));
	return [(dht=="auto") || (dht=="on") ? 1 : 0]
		.concat(this.getXMLValues(xml, 2, offset+dhtValueNames.length)[0]);
}

rTorrentStub.prototype.getsettingsResponse = function(values)
{
	if(!Array.isArray(values) || values.length < theRequestManager.stg.count + 1 ||
		!isPathValue(values[theRequestManager.stg.commands.indexOf("directory") + 1]))
	{
		this.faultString.push("Invalid settings response");
		return("");
	}
	var ret = {};
	ret.dht = values[0];
	for( var cmd=0; cmd<theRequestManager.stg.count; cmd++ )
	{
		var v = values[cmd+1];
		switch(theRequestManager.stg.commands[cmd])
		{
			case "hash_interval":
				v = iv(v)/1000;
				break;
			case "hash_read_ahead":
				v = iv(v)/1048576;
				break;
		}
		ret[theRequestManager.stg.commands[cmd]] = v;
	}
	theRequestManager.onResponse('stg', values.slice(1), ret);
	return(ret);
}

rTorrentStub.prototype.getfilesParseXML = function(xml)
{
	return this.getXMLValues(xml).slice(1);
}

rTorrentStub.prototype.getfilesResponse = function(values)
{
	var ret = {};
	var hash = this.hashes[0];
	ret[hash] = [];
	// A file's name is the daemon's string. Anything else, such as the
	// {name, pathKey} object a fork server sent before names=1, is refused
	// visibly rather than built into the file tree.
	if(!values.every(function(data) { return typeof data[0] === "string"; }))
	{
		this.faultString.push("Invalid file list response ["+this.action+"]");
		return(ret);
	}
	for(var j=0; j<values.length; j++)
	{
		var data = values[j];
		var fls = {};
		fls.name = data[0];
		var label = this.fileNameIndex === undefined ? null : data[this.fileNameIndex];
		if(label && typeof label === "object" && !Array.isArray(label) &&
			Object.prototype.hasOwnProperty.call(label, "displayName") && typeof label.displayName === "string" &&
			label.displayName.split('/').length === fls.name.split('/').length &&
			label.displayName.split('/').every(part => part !== "" && part !== "." && part !== ".." && !part.includes("\0")))
		{
			// Fork: the label is shown as the name. Tree identity and task
			// extensions keep the daemon's bytes (filePathKey()): the cell's byte
			// key keeps directories that JSON substitutes alike apart, and
			// without it the wire string stands in.
			fls.pathKey = (typeof label.pathKey === "string" && label.pathKey.split('/').length === fls.name.split('/').length &&
				/^(?:(?:[A-Za-z0-9_.~-]|%[0-9A-F]{2})+\/)*(?:[A-Za-z0-9_.~-]|%[0-9A-F]{2})+$/.test(label.pathKey)) ?
				label.pathKey : filePathKey(fls);
			fls.name = label.displayName;
		}
		fls.size = iv(data[3]);
		var get_size_chunks = iv(data[2]);	// f.get_size_chunks
		var get_completed_chunks = iv(data[1]);	// f.get_completed_chunks
		if(get_completed_chunks>get_size_chunks)
			get_completed_chunks = get_size_chunks;
		var get_completed_bytes = (get_size_chunks==0) ? 0 : fls.size/get_size_chunks*get_completed_chunks;
		fls.done = get_completed_bytes;
		fls.priority = data[4];

		theRequestManager.onResponse('fls', this.fileNameIndex === undefined ? data : data.slice(0, this.fileNameIndex), hash, ret);
		ret[hash].push(fls);
	}
	return(ret);
}

rTorrentStub.prototype.getpeersParseXML = function(xml)
{
	return this.getXMLValues(xml).slice(1);
}

rTorrentStub.prototype.getpeersResponse = function(values)
{
	var ret = {};
	for(var j=0;j<values.length;j++)
	{
		var data = values[j];
		var peer = {};
		peer.name = data[1];
		peer.ip = peer.name;
		var cv = data[2];
		var mycv = theBTClientVersion.get(data[11]);
		if((mycv.indexOf("Unknown")>=0) && (cv.indexOf("Unknown")<0))
			mycv = cv;
		peer.version = mycv;
		peer.flags = '';
		if(data[3]==1)			//	p.is_incoming
			peer.flags+='I';
		if(data[4]==1)			//	p.is_encrypted
			peer.flags+='E';
		peer.snubbed = 0;
		if(data[5]==1)			//	p.is_snubbed
		{
			peer.flags+='S';
			peer.snubbed = 1;
		}
		peer.done = iv(data[6]);		//	get_completed_percent
		peer.downloaded = iv(data[7]);		//	p.get_down_total
		peer.uploaded = iv(data[8]);		//	p.get_up_total
		peer.dl = iv(data[9]);			//	p.get_down_rate
		peer.ul = iv(data[10]);			//	p.get_up_rate
		peer.peerdl = iv(data[12]);		//	p.get_peer_rate
		peer.peerdownloaded = iv(data[13]);	//	p.get_peer_total
		peer.port = iv(data[14]);		//	p.get_port

		var id = data[0];

		theRequestManager.onResponse('prs', data, id, peer);
		ret[id] = peer;
	}
	return(ret);
}

rTorrentStub.prototype.gettrackersParseXML = function(xml)
{
	return this.getXMLValues(xml).slice(1);
}

rTorrentStub.prototype.gettrackersResponse = function(values)
{
	var ret = {};
	var hash = this.hashes[0];
	ret[hash] = [];
	for(var j=0;j<values.length;j++)
	{
		var data = values[j];
		var trk = {};
		trk.name = data[0];
		trk.type = data[1];
		trk.enabled = data[2];
		trk.group = data[3];
		trk.seeds = data[4];
		trk.peers = data[5];
		trk.downloaded = data[6];
		trk.interval = data[7];
		trk.last = data[8];

		const commands = this.trackerStatusCommands;
		if (commands?.length && data.length >= this.trackerStatusOffset + commands.length) {
			const status = Object.fromEntries(commands.map((command, i) => [command, data[this.trackerStatusOffset + i]]));
			const error = status["t.error_message"];
			const warning = status["t.warning_message"];

			if (iv(trk.enabled) === 0) {
				trk.state = "disabled";
				trk.status = theUILang.Disabled;
			}
			else if (!iv(status["t.success_counter"]) && !iv(status["t.failed_counter"])) {
				trk.state = "unannounced";
				trk.status = theUILang.trkNotAnnounced;
			}
			else if (iv(status["t.failed_time_last"]) > iv(status["t.success_time_last"])) {
				trk.failed = true;
				trk.state = "error";
				trk.status = error ? theUILang.Error + ": " + error : theUILang.Error;
			}
			else {
				trk.state = warning ? "warning" : "working";
				trk.status = warning ? theUILang.trkWarning + ": " + warning : theUILang.trkWorking;
			}
		}
		else if (!commands?.length)
			// Clears what a status column shows once the getters are dropped.
			trk.status = "";

		theRequestManager.onResponse('trk', data, hash, trk);

		ret[hash].push(trk);
	}
	return(ret);
}

rTorrentStub.prototype.getalltrackersParseXML = function(xml)
{
	const values = {};
	var allDatas = xml.getElementsByTagName('data');
	var delta = (this.hashes.length>1) ? 1 : 0;
	var cnt = delta;
	for( var i=0; i<this.hashes.length; i++)
	{
		const vs = this.getXMLValues(allDatas[cnt]);
		values[this.hashes[i]] = vs.slice(delta);
		cnt += vs.length + 1;
	}
	return values;
}

rTorrentStub.prototype.getalltrackersResponse = function(values)
{
	var ret = {};
	for( var hash in values )
	{
		ret[hash] = [];
		var torrent = values[hash];
		for(var j=0; j<torrent.length; j++)
		{
			var data = torrent[j];
			var trk = {};
			trk.name = data[0];
			trk.type = data[1];
			trk.enabled = data[2];
			trk.group = data[3];
			trk.seeds = data[4];
			trk.peers = data[5];
			trk.downloaded = data[6];

			theRequestManager.onResponse('trk', data, hash, trk);

			ret[hash].push(trk);
		}
	}
	return(ret);
}

/**
 * @typedef {Object} Torrent
 * @property {boolean} updated
 * @property {string} addtime - timestamp - number with quotes (e.g.: "123")
 * @property {string} base_path
 * @property {number} chkstate - rutracker_check plugin. See @ruTrackerChecker
 * @property {number} chktime
 * @property {string} chkmsg
 * @property {string} comment
 * @property {string} created - timestamp - number with quotes (e.g.: "123")
 * @property {number} dl
 * @property {number} done - percentage based on 1000 (1 = 0.1%, 1000 = 100%)
 * @property {number} downloaded
 * @property {number} eta
 * @property {string} free_diskspace - number with quotes (e.g.: "123")
 * @property {string} label
 * @property {string} msg
 * @property {number} multi_file
 * @property {string} name
 * @property {number} partially_done - 1 when every selected chunk is on disk, which a fully downloaded torrent also satisfies
 * @property {string} peers (format: "0 (0)")
 * @property {string} peers_actual - number with quotes (e.g.: "123")
 * @property {number} peers_all
 * @property {string} priority - number with quotes (e.g.: "123")
 * @property {string} private - number with quotes (e.g.: "123")
 * @property {number} ratio
 * @property {number} ratioday
 * @property {string} ratiogroup
 * @property {number} ratiomonth
 * @property {number} ratioweek
 * @property {string} remaining - number with quotes (e.g.: "123")
 * @property {number} sch_ignore
 * @property {string} seedingtime - number with quotes (e.g.: "123")
 * @property {string} seeds (format "0 (0)")
 * @property {number} seeds_actual
 * @property {number} seeds_all
 * @property {string} size - number with quotes (e.g.: "123")
 * @property {string} skip_total - number with quotes (e.g.: "123")
 * @property {number} state - mask
 * @property {string} state_changed - number with quotes (e.g.: "123")
 * @property {string} status (e.g. "Seeding")
 * @property {string} throttle
 * @property {string} tracker
 * @property {string} tracker_size
 * @property {number} ul
 * @property {number} uploaded
 */


/**
 * @typedef {Object} ListResponseType
 * @property {Object.<string, Torrent>} torrents
 * @property {Object.<string, number>} labels - count of labels
 * @property {Object.<string, number>} labels_size - cumulative size of torrents by label
 */

rTorrentStub.prototype.listParseXML = function(xml)
{
	// map values as in plugins/httprpc/action.php
	const dataValues = this.getXMLValues(xml).slice(1);
	const torrents = {};
	for(const values of dataValues) {
		torrents[values[0]] = values.slice(1);
	}
	return {
		t: torrents,
		// cache id (unused)
		cid: theRequestManager.cid,
		// deleted torrents
		d: Object.keys(theRequestManager.torrents)
			.filter(hash => !(hash in torrents)),
	};
}

/**
 * @param {Object} xml
 * @returns {ListResponseType}
 */
rTorrentStub.prototype.listResponse = function(data)
{
	if(!data)
		return("");
	if(Object.prototype.hasOwnProperty.call(data, "p"))
	{
		var paths = data.p;
		var validPaths = paths !== null && typeof paths === "object" && !Array.isArray(paths)
			&& data.t !== null && typeof data.t === "object" && Object.keys(paths).every(function(hash) {
				var value = paths[hash];
				return /^[a-f0-9]{40}$/i.test(hash) && Object.prototype.hasOwnProperty.call(data.t, hash)
					&& data.t[hash] !== null && typeof data.t[hash] === "object"
					&& (Object.prototype.hasOwnProperty.call(data.t[hash], 4) || Object.prototype.hasOwnProperty.call(data.t[hash], 25))
					&& value !== null && typeof value === "object" && !Array.isArray(value)
					&& Object.prototype.hasOwnProperty.call(value, "base") && isPathValue(value.base)
					&& Object.prototype.hasOwnProperty.call(value, "save") && isPathValue(value.save);
			});
		if(!validPaths)
		{
			this.invalidListResponse = true;
			this.faultString.push("Invalid list response ["+this.action+"]");
			return;
		}
	}
	if(Object.prototype.hasOwnProperty.call(data, "l"))
	{
		var labels = data.l;
		var validLabels = labels !== null && typeof labels === "object" && !Array.isArray(labels)
			&& data.t !== null && typeof data.t === "object" && Object.keys(labels).every(function(hash) {
				return /^[a-f0-9]{40}$/i.test(hash) && Object.prototype.hasOwnProperty.call(data.t, hash)
					&& data.t[hash] !== null && typeof data.t[hash] === "object"
					&& Object.prototype.hasOwnProperty.call(data.t[hash], 14)
					&& labels[hash] !== null && typeof labels[hash] === "object" && isLabelValue(labels[hash]);
			});
		if(!validLabels)
		{
			this.invalidListResponse = true;
			this.faultString.push("Invalid list response ["+this.action+"]");
			return;
		}
	}
	/** @type {ListResponseType} */
	var ret = { labels: {}, labels_size: {}, torrents: {} };
	// Admit the entire delta before changing the shared cache. PHP encodes empty
	// maps as [] and sparse row deltas as objects, so validate merged rows.
	var validMap = function(value) {
		return value !== null && typeof value === "object" &&
			(!Array.isArray(value) || value.length === 0);
	};
	var valid = validMap(data) && Number.isInteger(data.cid) &&
		validMap(data.t) && (data.full === undefined || data.full === 0 || data.full === 1) &&
		(data.d === undefined || (Array.isArray(data.d) && data.d.every(function(hash) {
			return typeof hash === "string" && /^[a-f0-9]{40}$/i.test(hash);
		})));
	if(valid)
	{
		var deleted = new Set(data.d || []);
		valid = Object.keys(data.t).every(function(hash) {
			var values = data.t[hash];
			if(!/^[a-f0-9]{40}$/i.test(hash) || values === null || typeof values !== "object")
				return false;
			if(!Object.keys(values).every(function(key) {
				return /^(0|[1-9][0-9]*)$/.test(key) &&
					(typeof values[key] === "string" || typeof values[key] === "number");
			}))
				return false;
			var previous = !data.full && !deleted.has(hash) &&
				theRequestManager.torrents[hash];
			var merged = Object.assign({}, previous || {}, values);
			return [4, 25, 29].every(function(key) { return typeof merged[key] === "string"; });
		});
	}
	if(!valid)
	{
		this.invalidListResponse = true;
		this.faultString.push("Invalid list response ["+this.action+"]");
		return;
	}
	theRequestManager.cid = data.cid;
	// Optional labels may describe only names included in this same delta.
	// An invalid map is ignored; the ordinary torrent rows remain usable.
	var names = data.n;
	if(!names || typeof names !== "object" || Array.isArray(names) ||
		!Object.keys(names).every(hash => /^[a-f0-9]{40}$/i.test(hash) &&
			Object.prototype.hasOwnProperty.call(data.t, hash) &&
			data.t[hash] && Object.prototype.hasOwnProperty.call(data.t[hash], 4) &&
			typeof data.t[hash][4] === "string" && typeof names[hash] === "string"))
		names = null;
	// A full answer lists every torrent there is, so anything held that it does
	// not mention is gone. Deletions are reported against a previous state the
	// server no longer has, and would otherwise never arrive.
	if(data.full)
	{
		theRequestManager.torrentNames = Object.create(null);
		theRequestManager.torrentPaths = Object.create(null);
		theRequestManager.torrentLabels = Object.create(null);
		for( var hash in theRequestManager.torrents )
			if(!(hash in data.t))
				delete theRequestManager.torrents[hash];
	}
	if(data.d)
		$.each( data.d, function( ndx, hash )
		{
			delete theRequestManager.torrents[hash];
			delete theRequestManager.torrentNames[hash];
			delete theRequestManager.torrentPaths[hash];
			delete theRequestManager.torrentLabels[hash];
		});
	$.each( data.t, function( hash, values )
	{
		if(Object.prototype.hasOwnProperty.call(values, 4))
		{
			delete theRequestManager.torrentNames[hash];
			if(names && Object.prototype.hasOwnProperty.call(names, hash))
				theRequestManager.torrentNames[hash] = names[hash];
		}
		if(Object.prototype.hasOwnProperty.call(values, 4) || Object.prototype.hasOwnProperty.call(values, 25))
		{
			delete theRequestManager.torrentPaths[hash];
			if(data.p && Object.prototype.hasOwnProperty.call(data.p, hash))
				theRequestManager.torrentPaths[hash] = data.p[hash];
		}
		if(Object.prototype.hasOwnProperty.call(values, 14))
		{
			delete theRequestManager.torrentLabels[hash];
			if(data.l && Object.prototype.hasOwnProperty.call(data.l, hash))
				theRequestManager.torrentLabels[hash] = data.l[hash];
		}
		if($type(theRequestManager.torrents[hash]))
		{
			$.each( values, function( ndx, value )
			{
				theRequestManager.torrents[hash][ndx] = value;
			});
		}
		else
			theRequestManager.torrents[hash] = values;
	});
	$.each( theRequestManager.torrents, function( hash, values )
	{
		var torrent = {};
		var state = 0;
		var is_open = iv(values[0]);
		var is_hash_checking = iv(values[1]);
		var get_state = iv(values[3]);
		var get_hashing = iv(values[23]);
		var is_active = iv(values[28]);
		torrent.msg = values[29];
		if(is_open!=0)
		{
			state|=dStatus.started;
			if((get_state==0) || (is_active==0))
				state|=dStatus.paused;
		}
		if(get_hashing!=0)
			state|=dStatus.hashing;
		if(is_hash_checking!=0)
			state|=dStatus.checking;
		if(torrent.msg.length && torrent.msg!="Tracker: [Tried all trackers.]")
			state|=dStatus.error;
		torrent.state = state;
		// Fork: the label replaces the shown name; save_path compares the daemon's.
		torrent.path_name = values[4];
		torrent.name = Object.prototype.hasOwnProperty.call(theRequestManager.torrentNames, hash) ?
			theRequestManager.torrentNames[hash] : values[4];
		torrent.size = iv(values[5]);
		var get_completed_chunks = iv(values[6]);
		var get_hashed_chunks = iv(values[24]);
		var get_size_chunks = iv(values[7]);
		var chunks_processing = (is_hash_checking==0) ? get_completed_chunks : get_hashed_chunks;
		torrent.done = Math.floor(chunks_processing/get_size_chunks*1000);
		torrent.downloaded = iv(values[8]);
		torrent.uploaded = iv(values[9]);
		torrent.ratio = iv(values[10]);
		torrent.ul = iv(values[11]);
		torrent.dl = iv(values[12]);
		var get_chunk_size = iv(values[13]);
		torrent.eta = (torrent.dl>0) ? Math.floor((get_size_chunks-get_completed_chunks)*get_chunk_size/torrent.dl) : -1;
		var labelValue = theRequestManager.torrentLabels[hash];
		if(labelValue === undefined)
		{
			try { labelValue = decodeURIComponent(values[14]).trim(); }
			catch(error) { labelValue = ''; }
		}
		torrent.label_value = labelValue;
		torrent.label = labelDisplay(labelValue);
		torrent.label_id = labelId(labelValue);
		if(!theRequestManager.labelPaths[torrent.label_id])
			theRequestManager.labelPaths[torrent.label_id] = labelTreePath(labelValue);
		torrent.label_path = theRequestManager.labelPaths[torrent.label_id];

		var get_peers_not_connected = iv(values[16]);
		var get_peers_connected = iv(values[17]);
		var get_peers_all = get_peers_not_connected+get_peers_connected;
		torrent.peers_actual = values[15];
		torrent.peers_all = get_peers_all;
		torrent.seeds_actual = values[18];
		torrent.seeds_all = get_peers_all;
		torrent.remaining = values[19];
		torrent.priority = values[20];
		torrent.state_changed = values[21];
		torrent.skip_total = values[22];
		torrent.base_path = values[25];
		var pos = torrent.base_path.lastIndexOf('/');
		torrent.save_path = (torrent.base_path.substring(pos+1) === torrent.path_name) ?
			torrent.base_path.substring(0,pos) : torrent.base_path;
		if(Object.prototype.hasOwnProperty.call(theRequestManager.torrentPaths, hash))
		{
			var pathValues = theRequestManager.torrentPaths[hash];
			torrent.base_path = pathDisplay(pathValues.base);
			torrent.save_path = pathDisplay(pathValues.save);
			torrent.save_path_value = pathValues.save;
		}
		torrent.created = values[26];
		torrent.tracker_size = values[27];
		try {
		torrent.comment = values[30];
		if(torrent.comment.search("VRS24mrker")==0)
			torrent.comment = decodeURIComponent(torrent.comment.substr(10));
		} catch(e) { torrent.comment = ''; }
		torrent.free_diskspace = values[31];
		torrent.private = values[32];
		torrent.multi_file = iv(values[33]);
		// 1 when every selected chunk is on disk. A fully downloaded torrent
		// satisfies that too, so callers that mean "selected done but torrent
		// incomplete" have to pair it with the percentage. iv() answers 0 for a
		// missing value, so a daemon that does not send the field reads as 0.
		torrent.partially_done = iv(values[34]);
		torrent.seeds = torrent.seeds_actual + " (" + torrent.seeds_all + ")";
		torrent.peers = torrent.peers_actual + " (" + torrent.peers_all + ")";
		theRequestManager.onResponse('trt', [null].concat(values), hash, torrent);
		ret.torrents[hash] = torrent;
		torrent = null; // clean up memory leak
	});
	data = null; // clean up memory leak
	return( ret );
}

rTorrentStub.prototype.isError = function()
{
	return(this.faultString.length);
}

rTorrentStub.prototype.logErrorMessages = function()
{
	for(var i in this.faultString)
		noty(this.faultString[i],"error");
}

function Ajax(URI, isASync, onComplete, onTimeout, onError, reqTimeout, partialData)
{
	var stub = URI instanceof rTorrentStub ? URI : new rTorrentStub(URI);
	// A failed request and a rejected list reach the error callback with the
	// same arguments, including the daemon state named by X-rTorrent-State.
	var reportError = function(jqXHR, status, textStatus, response)
	{
		onError(status+" ["+textStatus+","+stub.action+"]", response,
			rTorrentStateHeader(jqXHR));
	};
	var request = $.ajax(
	{
		type: stub.method,
		url: stub.mountPoint,
		async: (isASync == null) ? true : isASync,
		contentType: stub.contentType,
		data: (stub.content == null) ? "" : stub.content,
		processData: false,
		timeout: reqTimeout || 10000,
		cache: stub.cache,
		ifModified: stub.ifModified,
		dataType: stub.dataType,
		traditional: true,
		global: true
	});

	request.fail(function(jqXHR, textStatus, errorThrown)
	{
		Ajax_UpdateTime(jqXHR);

		if((jqXHR.status == 401) && !stub.handleUnauthorizedAsError)
			// Auth normally navigates globally. A request owning a terminal lock can
			// opt into its scoped error callback so it can diagnose and release.
		{
			if(!theWebUI.authExpired)
			{
				theWebUI.authExpired = true;
				window.location.reload();	// navigation -> auth layer redirects to login
			}
			stub = null;
			return;
		}
		// A local timeout or status-zero transport failure cannot prove whether a
		// settings write (or its restore) completed remotely. A scoped callback
		// keeps that Save locked instead of treating the client timer as a barrier.
		if(((jqXHR.status == 0) || (textStatus=="timeout")) && stub.finishIndeterminateFailure())
		{
			stub = null;
			return;
		}
		if(stub.dropTrackerStatusCommands(jqXHR.responseText))
		{
			Ajax(stub.URI, isASync, onComplete, onTimeout, onError, reqTimeout);
			stub = null;
			return;
		}
		if((textStatus=="timeout") && ($type(onTimeout) == "function"))
			onTimeout();
		else if($type(onError) == "function")
		{
			var status = "Status unavailable";
			var response = "Response unavailable";
			try { status = jqXHR.status; response = jqXHR.responseText; } catch(e) {};
			if( stub.dataType=="script" )
				response = errorThrown;
			else
				response = getXMLRPCFaultString(response);
			const rateWrite = jqXHR.getResponseHeader && jqXHR.getResponseHeader("X-rTorrent-Rate-Write");
			if(rateWrite === "not-sent")
				response = theUILang.Rate_limit_not_sent;
			else if(rateWrite === "not-saved")
				response = theUILang.Rate_limit_not_saved;
			reportError(jqXHR, status, textStatus, response);
		}
		stub.finishSetsettingsFailure();
		stub = null; // Cleanup memory leak
	});

	request.done(function(data, textStatus, jqXHR)
	{
		Ajax_UpdateTime(jqXHR);

		var responseText = stub.getResponse(data);
		if(stub.isError() && stub.dropTrackerStatusCommands(stub.faultString.join("\n")))
		{
			Ajax(stub.URI, isASync, onComplete, onTimeout, onError, reqTimeout);
			stub = null;
			return;
		}
		// The error callback reports a rejected list; a second notice would repeat it.
		var rejectedList = stub.invalidListResponse && ($type(onError)=="function");
		if(!rejectedList)
			stub.logErrorMessages();
		if(!stub.isError()) {
			if (partialData) {
				if (responseText instanceof Object && !(responseText instanceof XMLDocument)) {
					// merge responses for this.hashes with previous partialData
					Object.assign(responseText, partialData);
				} else if (responseText instanceof String) {
					// keep the first part's answer
					responseText = partialData;
				}
			}
			// If the ajax call is pending
			if (stub.commandOffset < stub.commands.length) {
				stub.makeNextMultiCall();
				Ajax(stub, isASync, onComplete, onTimeout, onError, reqTimeout, responseText);
			} else {
				if(stub.listRequired) {
					Ajax("?list=1", isASync, onComplete, onTimeout, onError, reqTimeout);
				} else {
					switch($type(onComplete)) {
						case "function": {
							onComplete(responseText);
							break;
						}
						case "array": {
							onComplete[0].apply(onComplete[1], new Array(responseText, onComplete[2]));
							break;
						}
					}
				}
			}
			responseText = null; // Cleanup memory leak
		}
		else
		{
			if(rejectedList)
				reportError(jqXHR, jqXHR.status, "parsererror", "Invalid list response");
			if(stub.xmlRPCFault)
				stub.finishSetsettingsFailure();
			stub.finishXMLFailure();
		}
		stub = null; // Cleanup memory leak
	});

	// Nullify ajax request varriables to cleanup up memory leaks
	request.onreadystatechange = null;
	request = null;
}

function Ajax_UpdateTime(jqXHR)
{
	// X-Server-Timestamp is emitted by CachedEcho::send for this purpose and is
	// produced when the response is, including on the conditional-GET path.
	// Date can arrive from any intermediary, so a cached or revalidated
	// response carries the age of the cache into every duration on the page.
	var timestamp = jqXHR.getResponseHeader("X-Server-Timestamp");
	var serverDelta = (timestamp != null) ? new Date().getTime()-iv(timestamp)*1000 : null;

	if(theWebUI.serverDeltaTime==0 && serverDelta!==null)
		theWebUI.serverDeltaTime = serverDelta;

	if(theWebUI.deltaTime==0)
	{
		if(serverDelta!==null)
			theWebUI.deltaTime = serverDelta;
		else
		{
			var diff = 0;
			try { diff = new Date().getTime()-Date.parse(jqXHR.getResponseHeader("Date")); } catch(e) { diff = 0; };
			theWebUI.deltaTime = iv(diff);
			diff = null; // Cleanup memory leak
		}
	}
	timestamp = null; // Cleanup memory leak
	jqXHR = null; // Cleanup memory leak
}

// Recalculate time deltas after browser sleep/tab suspension
document.addEventListener("visibilitychange", function()
{
	if(!document.hidden)
	{
		theWebUI.deltaTime = 0;
		theWebUI.serverDeltaTime = 0;
	}
});

$(document).ready(function()
{
	var timer = null;

	$(document).ajaxStart( function()
	{
		timer = window.setTimeout( function()
		{
			$('#ind').css( { visibility: 'visible' } )
		}, 500);
	});
	$(document).ajaxStop( function()
	{
	        if(timer)
        	{
        		window.clearTimeout(timer);
	        	timer = null;
		}
		$('#ind').css( { visibility: "hidden" } );
	});
});
